<?php
namespace App\Http\Controllers;

use App\Models\Hostel;
use App\Models\Resident;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class PublicProfileController extends Controller
{
    private function hostel(string $token): Hostel
    {
        try { $id = Crypt::decryptString($token); } catch (\Exception $e) { abort(404); }
        return Hostel::findOrFail($id);
    }
    private function key(Hostel $hostel): string { return 'self_profile_'.$hostel->id; }
    public function show(string $encodedHostelId)
    {
        $hostel = $this->hostel($encodedHostelId);
        return response()->view('public.self-profile', compact('hostel','encodedHostelId'))->header('Cache-Control','no-store');
    }
    public function lookup(Request $request, string $encodedHostelId)
    {
        $hostel = $this->hostel($encodedHostelId);
        $request->validate(['phone'=>'required|string|max:20']);
        $key = $this->key($hostel);
        $request->session()->forget($key);
        $phone = preg_replace('/[\s()+-]/','',$request->phone);
        abort_unless(preg_match('/^(?:91)?([6-9][0-9]{9})$/D',$phone,$m),422,'Enter a valid mobile number.');
        $rows = Resident::where('hostel_id',$hostel->id)->where('status','ACTIVE')->whereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone,' ',''),'-',''),'+',''),'(',''),')','') IN (?,?)",[$m[1],'91'.$m[1]])->limit(2)->get();
        if ($rows->count() === 1 && filter_var($rows[0]->email,FILTER_VALIDATE_EMAIL)) {
            $resident = $rows[0];
            $otp = (string) random_int(100000,999999);
            Mail::raw('Your hostel profile verification code is '.$otp.'. Valid for 5 minutes. Do not share it.',function($message) use ($resident){ $message->to($resident->email)->subject('Hostel profile verification'); });
            $request->session()->put($key,['id'=>$resident->id,'hash'=>hash_hmac('sha256',$otp,config('app.key')),'expires'=>time()+300,'attempts'=>0]);
        }
        return response()->json(['message'=>'If your active profile has a registered email, a code has been sent. Otherwise contact the hostel office.']);
    }
    public function verify(Request $request,string $encodedHostelId)
    {
        $hostel=$this->hostel($encodedHostelId); $key=$this->key($hostel);
        $request->validate(['otp'=>'required|digits:6']);
        $state=$request->session()->get($key,[]);
        abort_unless(isset($state['hash']) && $state['expires']>=time() && $state['attempts']<5,422,'Code expired. Request a new code.');
        $state['attempts']++; $request->session()->put($key,$state);
        abort_unless(hash_equals($state['hash'],hash_hmac('sha256',(string)$request->otp,config('app.key'))),422,'Invalid code.');
        $resident=Resident::with(['room','bed'])->whereKey($state['id'])->where('hostel_id',$hostel->id)->where('status','ACTIVE')->firstOrFail();
        $request->session()->regenerate();
        $request->session()->put($key,['id'=>$resident->id,'verified'=>true,'expires'=>time()+600]);
        return response()->json(['name'=>$resident->name,'room'=>$resident->room?->room_no,'bed'=>$resident->bed?->bed_no,'photo'=>$resident->profile_image ? asset('assets/residents/'.rawurlencode($resident->profile_image)) : null])->header('Cache-Control','no-store');
    }
    public function update(Request $request,string $encodedHostelId)
    {
        $hostel=$this->hostel($encodedHostelId); $key=$this->key($hostel); $state=$request->session()->get($key,[]);
        abort_unless(($state['verified']??false) && $state['expires']>=time(),403,'Verify your profile again.');
        $request->validate(['profile_image'=>'required|image|mimes:jpg,jpeg,png,webp|max:10240|dimensions:max_width=6000,max_height=6000']);
        abort_unless(extension_loaded('gd'),503,'Image compression unavailable. Contact management.');
        $file=$request->file('profile_image'); $info=getimagesize($file->getPathname());
        abort_unless($info && $info[0]*$info[1]<=16000000,422,'Image resolution is too large.');
        $src=@imagecreatefromstring(file_get_contents($file->getPathname())); abort_unless($src,422,'Invalid image.');
        if ($info[2]===IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $orientation=(@exif_read_data($file->getPathname())['Orientation']??1);
            if (in_array($orientation,[2,4,5,7])) imageflip($src,in_array($orientation,[2,5,7])?IMG_FLIP_HORIZONTAL:IMG_FLIP_VERTICAL);
            $angle=match($orientation){3=>180,5,8=>90,6,7=>-90,default=>0};
            if ($angle) { $rot=imagerotate($src,$angle,0); if ($rot) { imagedestroy($src); $src=$rot; } }
        }
        $w=imagesx($src); $h=imagesy($src); $scale=min(1,800/max($w,$h));
        $dst=imagecreatetruecolor(max(1,(int)round($w*$scale)),max(1,(int)round($h*$scale)));
        imagefill($dst,0,0,imagecolorallocate($dst,255,255,255)); imagecopyresampled($dst,$src,0,0,0,0,imagesx($dst),imagesy($dst),$w,$h); imagedestroy($src);
        $dir=public_path('assets/residents'); if (!is_dir($dir)) mkdir($dir,0755,true);
        $name='profile_'.Str::uuid().'.jpg'; $path=$dir.'/'.$name;
        try {
            for($q=82;$q>=42;$q-=10){ if(!imagejpeg($dst,$path,$q)) throw new \RuntimeException('Image write failed'); clearstatcache(true,$path); if(filesize($path)<=200*1024) break; }
            abort_if(filesize($path)>200*1024,422,'Photo could not be compressed. Try another image.');
            DB::transaction(function() use($state,$hostel,$name){ $r=Resident::whereKey($state['id'])->where('hostel_id',$hostel->id)->where('status','ACTIVE')->lockForUpdate()->firstOrFail(); $r->profile_image=$name; $r->save(); });
        } catch(\Throwable $e){ if(is_file($path)) @unlink($path); throw $e; } finally { imagedestroy($dst); }
        $request->session()->forget($key);
        return response()->json(['message'=>'Profile photo updated successfully.','photo'=>asset('assets/residents/'.$name)]);
    }
}
