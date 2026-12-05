<?php

namespace App\Http\Controllers;

use App\Models\Hostel;
use App\Models\Resident;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class PublicProfileController extends Controller
{
    private function hostel(string $token): Hostel
    {
        try {
            $id = Crypt::decryptString($token);
        } catch (\Exception $e) {
            abort(404);
        }
        return Hostel::findOrFail($id);
    }
    private function key(Hostel $hostel): string
    {
        return 'self_profile_' . $hostel->id;
    }
    public function show(string $encodedHostelId)
    {
        $hostel = $this->hostel($encodedHostelId);
        return response()->view('public.self-profile', compact('hostel', 'encodedHostelId'))->header('Cache-Control', 'no-store');
    }
    public function lookup(Request $request, string $encodedHostelId)
    {
        $hostel = $this->hostel($encodedHostelId);
        $request->validate(['phone' => 'required|string|max:20']);
        $key = $this->key($hostel);
        $request->session()->forget($key);
        $phone = preg_replace('/[\s()+-]/', '', $request->phone);
        abort_unless(preg_match('/^(?:91)?([6-9][0-9]{9})$/D', $phone, $m), 422, 'Enter a valid mobile number.');
        $rows = Resident::where('hostel_id', $hostel->id)->where('status', 'ACTIVE')->whereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone,' ',''),'-',''),'+',''),'(',''),')','') IN (?,?)", [$m[1], '91' . $m[1]])->limit(2)->get();
        abort_unless($rows->count() === 1, 422, 'No unique active resident found. Contact the office.');
        $r = $rows[0];
        $request->session()->put($key, ['id' => $r->id, 'phone' => $r->phone, 'old_email' => (string)$r->email, 'lookup_expires' => time() + 900]);
        return response()->json(['has_email' => trim((string)$r->email) !== ''])->header('Cache-Control', 'no-store');
    }
    public function sendOtp(Request $request, string $encodedHostelId)
    {
        $hostel = $this->hostel($encodedHostelId);
        $key = $this->key($hostel);
        $request->validate(['action' => 'required|in:existing,change,add,new', 'email' => 'nullable|email:rfc|max:255']);
        $s = $request->session()->get($key, []);
        abort_unless(isset($s['id'], $s['lookup_expires']) && $s['lookup_expires'] >= time(), 422, 'Search your mobile again.');
        $r = Resident::whereKey($s['id'])->where('hostel_id', $hostel->id)->where('status', 'ACTIVE')->firstOrFail();
        abort_unless((string)$r->email === $s['old_email'] && $r->phone === $s['phone'], 403, 'Profile changed. Search again.');
        $action = $request->action;
        abort_if($action === 'add', 403, 'Contact the hostel office to register your email securely.');
        $has = trim($s['old_email']) !== '';
        $limit = 'profile-mail:' . $r->id;
        if ($action === 'add') {
            abort_if($has, 422, 'Email already registered.');
            $request->validate(['email' => 'required|email:rfc|max:255']);
            $email = trim($request->email);
        } elseif ($action === 'new') {
            abort_unless($has && ($s['change_authorized_until'] ?? 0) >= time(), 403, 'Verify your existing email first.');
            $request->validate(['email' => 'required|email:rfc|max:255']);
            $email = trim($request->email);
        } else {
            abort_unless($has, 422, 'Add an email first.');
            $email = trim($s['old_email']);
        }
        abort_unless(filter_var($email, FILTER_VALIDATE_EMAIL), 422, 'Invalid email. Contact the office.');
        if (RateLimiter::tooManyAttempts($limit, 5)) {
            $seconds = max(1, RateLimiter::availableIn($limit));
            return response()->json(['message' => 'Please wait before requesting another OTP.', 'retry_after' => $seconds], 429)->header('Retry-After', (string)$seconds);
        }
        RateLimiter::hit($limit, 300);
        $otp = (string)random_int(100000, 999999);
        unset($s['hash'], $s['verified']);
        $request->session()->put($key, $s);
        try {
            Mail::raw('Your hostel profile OTP is ' . $otp . '. Valid for 5 minutes.', function ($m) use ($email) {
                $m->to($email)->subject('Hostel profile verification');
            });
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => 'Unable to send OTP. Try again.'], 503);
        }
        $request->session()->put($key, array_merge($s, ['hash' => hash_hmac('sha256', $otp, config('app.key')), 'expires' => time() + 300, 'attempts' => 0, 'email' => $email, 'action' => $action]));
        return response()->json(['message' => 'OTP sent. Check your email.']);
    }
    public function verify(Request $request, string $encodedHostelId)
    {
        $hostel = $this->hostel($encodedHostelId);
        $key = $this->key($hostel);
        $request->validate(['otp' => 'required|digits:6']);
        $s = $request->session()->get($key, []);
        abort_unless(isset($s['hash']) && $s['expires'] >= time() && $s['attempts'] < 5, 422, 'OTP expired. Start again.');
        $s['attempts']++;
        $request->session()->put($key, $s);
        abort_unless(hash_equals($s['hash'], hash_hmac('sha256', (string)$request->otp, config('app.key'))), 422, 'Invalid OTP.');
        unset($s['hash']);
        $request->session()->put($key, $s);
        $r = DB::transaction(function () use ($s, $hostel) {
            $r = Resident::whereKey($s['id'])->where('hostel_id', $hostel->id)->where('status', 'ACTIVE')->lockForUpdate()->firstOrFail();
            abort_unless((string)$r->email === $s['old_email'] && $r->phone === $s['phone'], 403, 'Profile changed. Start again.');
            if (in_array($s['action'], ['add', 'new'], true)) {
                $r->email = $s['email'];
                $r->saveOrFail();
            }
            return $r->load(['room', 'bed']);
        });
        $request->session()->regenerate();
        if ($s['action'] === 'change') {
            $s['change_authorized_until'] = time() + 600;
            $s['lookup_expires'] = time() + 600;
            $request->session()->put($key, $s);
            return response()->json(['change_email' => true, 'csrf_token' => $request->session()->token()]);
        }
        $request->session()->put($key, ['id' => $r->id, 'verified' => true, 'expires' => time() + 900, 'email' => $r->email, 'phone' => $r->phone]);
        return response()->json(array_merge($this->profileData($r), ['csrf_token' => $request->session()->token()]))->header('Cache-Control', 'no-store');
    }
    private function profileData(Resident $resident): array
    {
        return ['name' => $resident->name, 'room' => $resident->room?->room_no, 'bed' => $resident->bed?->bed_no, 'photo' => $resident->profile_image && is_file(public_path('assets/residents/' . basename($resident->profile_image))) ? asset('assets/residents/' . rawurlencode($resident->profile_image)) : null];
    }
    public function update(Request $request, string $encodedHostelId)
    {
        $hostel = $this->hostel($encodedHostelId);
        $key = $this->key($hostel);
        $state = $request->session()->get($key, []);
        abort_unless(($state['verified'] ?? false) && $state['expires'] >= time(), 403, 'Verify your profile again.');
        $request->validate(['profile_image' => 'required|image|mimes:jpg,jpeg,png,webp|max:10240|dimensions:max_width=6000,max_height=6000']);
        abort_unless(extension_loaded('gd'), 503, 'Image compression unavailable. Contact management.');
        $file = $request->file('profile_image');
        $info = getimagesize($file->getPathname());
        abort_unless($info && $info[0] * $info[1] <= 16000000, 422, 'Image resolution is too large.');
        $src = @imagecreatefromstring(file_get_contents($file->getPathname()));
        abort_unless($src, 422, 'Invalid image.');
        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $orientation = (@exif_read_data($file->getPathname())['Orientation'] ?? 1);
            if (in_array($orientation, [2, 4, 5, 7])) imageflip($src, in_array($orientation, [2, 5, 7]) ? IMG_FLIP_HORIZONTAL : IMG_FLIP_VERTICAL);
            $angle = match ($orientation) {
                3 => 180,
                5, 8 => 90,
                6, 7 => -90,
                default => 0
            };
            if ($angle) {
                $rot = imagerotate($src, $angle, 0);
                if ($rot) {
                    imagedestroy($src);
                    $src = $rot;
                }
            }
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, 800 / max($w, $h));
        $dst = imagecreatetruecolor(max(1, (int)round($w * $scale)), max(1, (int)round($h * $scale)));
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, imagesx($dst), imagesy($dst), $w, $h);
        imagedestroy($src);
        $dir = public_path('assets/residents');
        if (!is_dir($dir)) mkdir($dir, 0755, true);
        $name = 'profile_' . Str::uuid() . '.jpg';
        $path = $dir . '/' . $name;
        $old = null;
        try {
            for ($q = 82; $q >= 42; $q -= 10) {
                if (!imagejpeg($dst, $path, $q)) throw new \RuntimeException('Image write failed');
                clearstatcache(true, $path);
                if (filesize($path) <= 200 * 1024) break;
            }
            abort_if(filesize($path) > 200 * 1024, 422, 'Photo could not be compressed. Try another image.');
            DB::transaction(function () use ($state, $hostel, $name, &$old) {
                $r = Resident::whereKey($state['id'])->where('hostel_id', $hostel->id)->where('status', 'ACTIVE')->lockForUpdate()->firstOrFail();
                abort_unless($r->email === $state['email'] && $r->phone === $state['phone'], 403, 'Profile changed. Verify again.');
                $old = $r->profile_image;
                $r->profile_image = $name;
                $r->saveOrFail();
            });
        } catch (\Throwable $e) {
            if (is_file($path)) @unlink($path);
            throw $e;
        } finally {
            imagedestroy($dst);
        }
        if ($old && $old !== $name && basename($old) === $old && !Resident::where('profile_image', $old)->orWhere('aadhar_document', $old)->orWhere('application_document', $old)->exists()) {
            try {
                \Illuminate\Support\Facades\File::delete($dir . '/' . $old);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $request->session()->forget($key);
        return response()->json(['message' => 'Profile photo updated successfully.', 'photo' => asset('assets/residents/' . $name)]);
    }
}
