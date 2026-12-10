<?php

namespace App\Http\Controllers;

use App\Models\Resident;
use App\Models\Hostel;
use App\Models\Room;
use App\Models\Bed;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use App\Models\ResidentStay;
use App\Services\ResidentStayService;
use Barryvdh\DomPDF\Facade\Pdf;

class ResidentController extends Controller
{
    /* =========================================================
     |  INDEX
     ========================================================= */

    public function index(Request $request)
    {
        $user = auth()->user();

        $residents = $this->buildFilteredQuery($request)->get();

        $hostelQuery = Hostel::orderBy('hostel_name');
        if (!$user->isAdmin()) {
            $hostelQuery->whereIn('id', $user->hostel_ids ?? []);
        }
        $hostels = $hostelQuery->get([
            'id',
            'hostel_name',
            'hostel_code',
            'employee_code_prefix',
        ]);

        $roomQuery = Room::with(['hostel', 'beds' => function ($q) {
            $q->where('status', 'VACANT')->orderBy('bed_no');
        }])->orderBy('room_no');

        if (!$user->isAdmin()) {
            $roomQuery->whereIn('hostel_id', $user->hostel_ids ?? []);
        }
        $rooms = $roomQuery->get();

        $roomsJson = [];
        foreach ($rooms as $r) {
            $bedsArr = [];
            foreach ($r->beds as $b) {
                $bedsArr[] = [
                    'id'       => $b->id,
                    'bed_no'   => $b->bed_no,
                    'bed_type' => $b->bed_type,
                ];
            }
            $roomsJson[] = [
                'id'           => $r->id,
                'hostel_id'    => $r->hostel_id,
                'room_no'      => $r->room_no,
                'room_type_id' => $r->room_type_id,
                'beds'         => $bedsArr,
            ];
        }

        $nextResidentCode = $this->generateResidentCode();
        $nextEmployeeCode = 'Auto-generated on save';
        $statusFilter     = $request->input('status', 'active');

        return view('admin.residents.index', compact(
            'residents',
            'hostels',
            'rooms',
            'roomsJson',
            'statusFilter',
            'nextResidentCode',
            'nextEmployeeCode'
        ));
    }

    /* =========================================================
     |  🔄 LIVE FILTER / LIVE LIST (AJAX — returns cards HTML)
     ========================================================= */

    public function filter(Request $request)
    {
        $residents = $this->buildFilteredQuery($request)->get();

        return response()->json([
            'success' => true,
            'count'   => $residents->count(),
            'html'    => $this->buildCardsHtml($residents, $request),
        ]);
    }

    /* =========================================================
     |  🔧 BUILD CARDS HTML (inline — no extra blade file)
     ========================================================= */

    protected function buildCardsHtml($residents, Request $request): string
    {
        if ($residents->isEmpty()) {
            $status = $request->input('status', 'active');

            $msg = $status === 'active'
                ? 'No active residents. Try changing the Status filter to "All Residents".'
                : ($status === 'vacated'
                    ? 'No vacated residents found.'
                    : 'Get started by adding your first resident.');

            return '<div class="rs-empty">'
                .   '<div class="rs-empty-icon"><i class="bi bi-people"></i></div>'
                .   '<h5>No Residents</h5>'
                .   '<p>' . e($msg) . '</p>'
                .   '<button type="button" class="rs-btn-primary" onclick="openCreateModal()">'
                .     '<i class="bi bi-person-plus"></i> Add Resident'
                .   '</button>'
                . '</div>';
        }

        $html = '';
        foreach ($residents as $resident) {
            $html .= $this->renderResidentCard($resident);
        }
        return $html;
    }

    protected function renderResidentCard(Resident $resident): string
    {
        $statusLower = strtolower($resident->status);
        $foodLower   = strtolower($resident->food_status);
        $initial     = strtoupper(substr($resident->name, 0, 2));

        $hasImage = $resident->profile_image
            && file_exists(public_path('assets/residents/' . $resident->profile_image));

        $avatar = $hasImage
            ? '<img src="' . e(asset('assets/residents/' . $resident->profile_image)) . '" alt="' . e($resident->name) . '">'
            : e($initial);

        $hostelName = $resident->hostel->hostel_name ?? 'N/A';
        $roomNo     = $resident->room->room_no ?? 'N/A';
        $bedNo      = $resident->bed->bed_no ?? 'N/A';
        $joined     = $resident->joining_date
            ? $resident->joining_date->format('d M Y')
            : 'N/A';
        $createdAt  = $resident->created_at
            ? $resident->created_at->format('d M Y')
            : '';
        $rent       = number_format((float) $resident->rent_amount, 0);
        $deposit    = number_format((float) $resident->deposit_amount, 0);

        $resId       = (int) $resident->id;
        $hostelId    = (int) $resident->hostel_id;
        $safeName    = e(addslashes($resident->name));
        $dataRoom    = e(strtolower($roomNo));
        $dataBed     = e(strtolower($bedNo));

        $foodIcon = $resident->food_status === 'WITH_FOOD' ? 'egg-fried' : 'cup-hot';
        $foodText = $resident->food_status === 'WITH_FOOD' ? 'With Food' : 'Without Food';

        $bioBadge = $resident->biometric_access
            ? '<span class="rs-badge biometric"><i class="bi bi-fingerprint"></i> Bio</span>'
            : '';

        $vacatedRow = '';
        if ($resident->status === 'VACATED' && $resident->vacate_date) {
            $vacatedRow = '<div class="rs-card-detail">'
                . '<i class="bi bi-box-arrow-right" style="color:#ef4444;"></i>'
                . '<span style="color:#ef4444;">Vacated '
                . e($resident->vacate_date->format('d M Y'))
                . '</span></div>';
        }

        $actionBtn = $resident->status === 'ACTIVE'
            ? '<button type="button" class="rs-icon-btn vacate" onclick="openVacateModal(' . $resId . ', \'' . $safeName . '\')" title="Vacate"><i class="bi bi-box-arrow-right"></i></button>'
            : '<button type="button" class="rs-icon-btn reactivate" onclick="reactivateResident(' . $resId . ', \'' . $safeName . '\')" title="Reactivate"><i class="bi bi-arrow-clockwise"></i></button>';

        return <<<HTML
<div class="rs-card {$statusLower}"
     data-id="{$resId}"
     data-name="{$this->e(strtolower($resident->name))}"
     data-code="{$this->e(strtolower($resident->resident_code))}"
     data-phone="{$this->e($resident->phone)}"
     data-hostel-id="{$hostelId}"
     data-status="{$this->e($resident->status)}"
     data-food="{$this->e($resident->food_status)}"
     data-room="{$dataRoom}"
     data-bed="{$dataBed}">

    <div class="rs-card-head">
        <div class="rs-avatar">{$avatar}</div>
        <div class="rs-card-title-wrap">
            <h3 class="rs-card-title" title="{$this->e($resident->name)}">{$this->e($resident->name)}</h3>
            <div class="rs-card-code">{$this->e($resident->resident_code)}</div>
        </div>
        <div class="rs-card-menu">
            <button type="button" class="rs-card-menu-btn" onclick="toggleCardMenu(event, {$resId})">
                <i class="bi bi-three-dots-vertical"></i>
            </button>
        </div>
    </div>

    <div class="rs-card-body">
        <div class="rs-badges">
            <span class="rs-badge {$statusLower}">
                <span class="rs-badge-dot"></span>
                {$this->e(ucfirst($statusLower))}
            </span>
            <span class="rs-badge {$foodLower}">
                <i class="bi bi-{$foodIcon}"></i>
                {$this->e($foodText)}
            </span>
            {$bioBadge}
        </div>

        <div class="rs-card-detail">
            <i class="bi bi-telephone"></i>
            <span>{$this->e($resident->phone)}</span>
        </div>

        <div class="rs-card-detail">
            <i class="bi bi-building"></i>
            <span>{$this->e($hostelName)}</span>
        </div>

        <div class="rs-card-detail">
            <i class="bi bi-door-open"></i>
            <span>Room {$this->e($roomNo)} • Bed {$this->e($bedNo)}</span>
        </div>

        <div class="rs-card-detail">
            <i class="bi bi-calendar-event"></i>
            <span>Joined {$this->e($joined)}</span>
        </div>

        {$vacatedRow}

        <div class="rs-rent-box">
            <div>
                <div class="rs-rent-label">Monthly Rent</div>
                <div class="rs-rent-value">₹{$rent}<small> /mo</small></div>
            </div>
            <div style="text-align:right;">
                <div class="rs-rent-label">Deposit</div>
                <div class="rs-rent-value" style="color:#3b82f6;">₹{$deposit}</div>
            </div>
        </div>
    </div>

    <div class="rs-card-footer">
        <span style="font-size:0.68rem; color:#9ca3af;">
            <i class="bi bi-clock"></i>
            {$this->e($createdAt)}
        </span>
        <div class="rs-card-actions">
            {$actionBtn}
            <button type="button" class="rs-icon-btn edit" onclick="openEditModal({$resId})" title="Edit">
                <i class="bi bi-pencil"></i>
            </button>
            <button type="button" class="rs-icon-btn delete" onclick="openDeleteModal({$resId}, '{$safeName}')" title="Delete">
                <i class="bi bi-trash"></i>
            </button>
        </div>
    </div>
</div>
HTML;
    }

    protected function e($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    /* =========================================================
     |  SHARED FILTER BUILDER
     ========================================================= */

    protected function buildFilteredQuery(Request $request)
    {
        $user = auth()->user();

        $query = Resident::with(['hostel', 'room', 'bed'])
            ->leftJoin('rooms as r_ord', 'residents.room_id', '=', 'r_ord.id')
            ->leftJoin('beds as b_ord', 'residents.bed_id', '=', 'b_ord.id')
            ->orderByRaw('CAST(r_ord.room_no AS UNSIGNED) ASC')
            ->orderByRaw('CAST(b_ord.bed_no AS UNSIGNED) ASC')
            ->orderBy('residents.name', 'ASC')
            ->select('residents.*');

        if (!$user->isAdmin()) {
            $query->whereIn('residents.hostel_id', $user->hostel_ids ?? []);
        }

        $statusFilter = $request->input('status', 'active');
        if ($statusFilter && $statusFilter !== 'all') {
            $query->where('residents.status', strtoupper($statusFilter));
        }

        if ($request->filled('hostel_id')) {
            $query->where('residents.hostel_id', $request->hostel_id);
        }

        if ($request->filled('food_status')) {
            $query->where('residents.food_status', $request->food_status);
        }

        if ($request->filled('room_no')) {
            $roomNo = $request->room_no;
            $query->whereHas('room', function ($q) use ($roomNo) {
                $q->where('room_no', 'LIKE', "%{$roomNo}%");
            });
        }

        if ($request->filled('bed_no')) {
            $bedNo = $request->bed_no;
            $query->whereHas('bed', function ($q) use ($bedNo) {
                $q->where('bed_no', 'LIKE', "%{$bedNo}%");
            });
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('residents.name', 'like', "%{$search}%")
                    ->orWhere('residents.resident_code', 'like', "%{$search}%")
                    ->orWhere('residents.phone', 'like', "%{$search}%")
                    ->orWhere('residents.employee_code', 'like', "%{$search}%");
            });
        }

        return $query;
    }

    /* =========================================================
     |  STORE
     ========================================================= */

    public function store(Request $request)
    {
        $autoResidentCode = $this->generateResidentCode();
        $request->merge(['resident_code' => $autoResidentCode]);

        $validator = Validator::make($request->all(), [
            'hostel_id' => [
                'required',
                'exists:hostels,id',
                function ($attr, $value, $fail) {
                    if (!auth()->user()->hasAccessToHostel($value)) {
                        $fail('You do not have access to this hostel.');
                    }
                },
            ],
            'room_id' => 'required|exists:rooms,id',
            'bed_id'  => [
                'required',
                'exists:beds,id',
                function ($attr, $value, $fail) use ($request) {
                    $bed = Bed::find($value);
                    if ($bed && $bed->room_id != $request->room_id) {
                        $fail('Selected bed does not belong to the selected room.');
                    }
                    if ($bed && $bed->status !== 'VACANT') {
                        $fail('Selected bed is not vacant.');
                    }
                },
            ],
            'resident_code'    => 'required|string|max:50|unique:residents,resident_code',
            'name'             => 'required|string|max:255',
            'phone'            => 'required|string|max:20',
            'parentsphone'     => 'nullable|string|max:20',
            'email'            => 'nullable|email|max:255',
            'aadhaar_no'       => 'nullable|string|max:20',
            'address'          => 'nullable|string|max:500',
            'dob'              => 'required|date|before:today',
            'joining_date'     => 'required|date|before_or_equal:today',
            'food_status'      => 'required|in:WITH_FOOD,WITHOUT_FOOD',
            'rent_amount'      => 'required|numeric|min:0|max:99999999.99|decimal:0,2',
            'deposit_amount'   => 'nullable|numeric|min:0',
            'status'           => 'nullable|in:ACTIVE,VACATED',
            'biometric_access' => 'nullable|boolean',
            'profile_image'        => 'nullable|image|mimes:jpeg,jpg,png,webp|max:2048',
            'aadhar_document'      => 'nullable|file|mimes:jpeg,jpg,png,pdf|max:5120',
            'application_document' => 'nullable|file|mimes:jpeg,jpg,png,pdf|max:5120',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors'  => $validator->errors(),
            ], 422);
        }

        DB::beginTransaction();
        try {
            $data = collect($validator->validated())->except(['profile_image', 'aadhar_document', 'application_document'])->all();
            $room = Room::whereKey($data['room_id'])->where('hostel_id', $data['hostel_id'])->first();
            $bed = Bed::whereKey($data['bed_id'])->lockForUpdate()->first();
            if (!$room || !$bed || $bed->room_id != $room->id || $bed->status !== 'VACANT' || Resident::where('bed_id', $bed->id)->where('status', 'ACTIVE')->exists()) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Invalid or unavailable bed allocation.'], 422);
            }


            if ($request->hasFile('profile_image')) {
                $data['profile_image'] = $this->saveFile($request->file('profile_image'), 'profile');
            }
            if ($request->hasFile('aadhar_document')) {
                $data['aadhar_document'] = $this->saveFile($request->file('aadhar_document'), 'aadhar');
            }
            if ($request->hasFile('application_document')) {
                $data['application_document'] = $this->saveFile($request->file('application_document'), 'application');
            }

            $data['status']           = $data['status'] ?? 'ACTIVE';
            $data['biometric_access'] = $request->has('biometric_access') ? (bool) $request->biometric_access : true;
            $data['deposit_amount']   = $data['deposit_amount'] ?? 0;

            $data['vacate_date'] = $data['status'] === 'VACATED' ? now()->toDateString() : null;
            $data['employee_code'] = null;
            $resident = Resident::create($data);
            app(ResidentStayService::class)->createFirstStay($resident);
            $employeeCode = $this->generateEmployeeCode($resident->hostel_id, $resident->id);
            $employeeCode = $this->ensureUniqueEmployeeCode($employeeCode, $resident->id);
            $resident->update(['employee_code' => $employeeCode]);

            if ($resident->status === 'ACTIVE') {
                $this->markBedOccupied($resident->bed_id);
            }
            $this->updateRoomStatus($resident->room_id);

            DB::commit();

            $resident = $resident->fresh()->load(['hostel', 'room', 'bed']);

            return response()->json([
                'success'  => true,
                'message'  => 'Resident registered successfully! Code: ' . $resident->resident_code,
                'resident' => $resident,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Failed to register resident: ' . $e->getMessage(),
            ], 500);
        }
    }

    /* =========================================================
     |  SHOW
     ========================================================= */

    public function show($id)
    {
        try {
            $resident = Resident::with(['hostel', 'room', 'bed'])->findOrFail($id);

            if (!auth()->user()->hasAccessToHostel($resident->hostel_id)) {
                return response()->json(['success' => false, 'message' => 'No access'], 403);
            }

            return response()->json([
                'success'  => true,
                'resident' => array_replace($resident->toArray(), [
                    'joining_date' => $resident->joining_date?->toDateString(),
                    'vacate_date' => $resident->vacate_date?->toDateString(),
                    'dob' => $resident->dob?->toDateString(),
                ]),
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Not found'], 404);
        }
    }

    /* =========================================================
     |  UPDATE
     ========================================================= */

    public function update(Request $request, $id)
    {
        $resident = Resident::findOrFail($id);

        if (!auth()->user()->hasAccessToHostel($resident->hostel_id)) {
            return response()->json(['success' => false, 'message' => 'No access'], 403);
        }

        $request->merge([
            'resident_code' => $resident->resident_code,
            'employee_code' => $resident->employee_code,
        ]);

        $validator = Validator::make($request->all(), [
            'hostel_id' => 'required|exists:hostels,id',
            'room_id'   => 'required|exists:rooms,id',
            'bed_id'    => 'required|exists:beds,id',
            'resident_code' => [
                'required',
                'string',
                'max:50',
                Rule::unique('residents', 'resident_code')->ignore($id),
            ],
            'name'             => 'required|string|max:255',
            'phone'            => 'required|string|max:20',
            'parentsphone'     => 'nullable|string|max:20',
            'email'            => 'nullable|email|max:255',
            'aadhaar_no'       => 'nullable|string|max:20',
            'address'          => 'nullable|string|max:500',
            'dob'              => 'required|date|before:today',
            'joining_date'     => 'required|date|before_or_equal:today',
            'vacate_date'      => 'nullable|date|after_or_equal:joining_date|before_or_equal:today',
            'food_status'      => 'required|in:WITH_FOOD,WITHOUT_FOOD',
            'rent_amount'      => 'required|numeric|min:0|max:99999999.99|decimal:0,2',
            'deposit_amount'   => 'nullable|numeric|min:0',
            'status'           => 'required|in:ACTIVE,VACATED',
            'employee_code'    => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('residents', 'employee_code')->ignore($id),
            ],
            'biometric_access' => 'nullable|boolean',
            'profile_image'        => 'nullable|image|mimes:jpeg,jpg,png,webp|max:2048',
            'aadhar_document'      => 'nullable|file|mimes:jpeg,jpg,png,pdf|max:5120',
            'application_document' => 'nullable|file|mimes:jpeg,jpg,png,pdf|max:5120',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $newFiles = [];
        $oldFiles = [];
        DB::beginTransaction();
        try {
            $resident = Resident::whereKey($id)->lockForUpdate()->firstOrFail();
            $oldBedId  = $resident->bed_id;
            $oldRoomId = $resident->room_id;
            $oldStatus = $resident->status;

            $data = collect($validator->validated())->except(['profile_image', 'aadhar_document', 'application_document'])->all();
            if (!auth()->user()->hasAccessToHostel($data['hostel_id']) || !auth()->user()->hasAccessToHostel($resident->hostel_id)) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'No access'], 403);
            }
            $data['joining_date'] = \Illuminate\Support\Carbon::parse($data['joining_date'])->toDateString();
            $data['vacate_date'] = !empty($data['vacate_date'])
                ? \Illuminate\Support\Carbon::parse($data['vacate_date'])->toDateString()
                : null;

            // A date entered in Edit Resident is an explicit vacate request.
            $newVacateDate = $data['vacate_date'];
            $oldVacateDate = $resident->vacate_date?->toDateString();
            $vacateChanged = $newVacateDate !== $oldVacateDate;
            $closingStay = $resident->status === 'ACTIVE' && $newVacateDate !== null;
            if ($newVacateDate !== null) {
                $data['status'] = 'VACATED';
            }
            $protectedChanges = [];
            foreach (['joining_date', 'hostel_id'] as $field) {
                $current = match ($field) {
                    'joining_date' => $resident->joining_date?->toDateString(),
                    'hostel_id' => (int) $resident->hostel_id,
                };
                $incoming = match ($field) {
                    'hostel_id' => (int) $data[$field],
                    default => $data[$field],
                };
                if ($incoming !== $current) $protectedChanges[] = $field;
            }
            $newRent = round((float) $data['rent_amount'], 2);
            $rentChanged = $newRent !== round((float) $resident->rent_amount, 2);
            if ($rentChanged && ($resident->status !== 'ACTIVE' || $closingStay)) {
                $protectedChanges[] = 'rent_amount';
            }
            if (!$closingStay && $data['status'] !== $resident->status) {
                $protectedChanges[] = 'status';
            }
            if ($resident->status === 'VACATED' && !$newVacateDate) {
                $protectedChanges[] = 'vacate_date';
            }
            if ($resident->status === 'VACATED' || $closingStay) {
                foreach (['bed_id', 'room_id'] as $field) {
                    if ((int) $data[$field] !== (int) $resident->{$field}) $protectedChanges[] = $field;
                }
            }
            if ($protectedChanges) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Historical changes require a dedicated workflow. Changed fields: ' . implode(', ', $protectedChanges),
                    'protected_fields' => $protectedChanges,
                ], 422);
            }
            if ($vacateChanged || $closingStay) {
                $stays = ResidentStay::where('resident_id', $resident->id)
                    ->orderByDesc('join_date')->orderByDesc('id')->lockForUpdate()->get();
                $stay = $stays->first();
                $openCount = $stays->whereNull('vacate_date')->count();
                if (!$stay || $newVacateDate < $stay->join_date->toDateString()
                    || ($closingStay && ($stay->vacate_date !== null || $openCount !== 1))
                    || (!$closingStay && ($openCount !== 0 || $stay->vacate_date?->toDateString() !== $oldVacateDate))) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => 'Invalid or inconsistent latest stay history.'], 422);
                }
                // Never silently invalidate a recorded monthly payment.
                $stay->vacate_date = $newVacateDate;
                foreach ($resident->payments()->lockForUpdate()->get() as $payment) {
                    $month = \Carbon\Carbon::create((int) $payment->year, (int) $payment->month, 1);
                    $start = $month->copy()->startOfMonth()->toDateString();
                    $end = $month->copy()->endOfMonth()->toDateString();
                    $overlaps = $stays->contains(function ($item) use ($start, $end) {
                        return $item->join_date->toDateString() <= $end
                            && (!$item->vacate_date || $item->vacate_date->toDateString() >= $start);
                    });
                    if (!$overlaps && ResidentStay::appliesToMonth($resident->id, $month)) {
                        DB::rollBack();
                        return response()->json(['success' => false, 'message' => 'Date correction would invalidate a payment for ' . $month->format('M Y') . '. Reconcile that payment first.'], 422);
                    }
                }
                if ($closingStay) {
                    app(ResidentStayService::class)->closeStay($resident, $newVacateDate);
                } else {
                    $stay->save();
                }
            }
            if ($rentChanged) {
                try {
                    app(ResidentStayService::class)->updateMonthlyRent($resident, $newRent);
                    $resident->refresh();
                } catch (\DomainException $e) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
                }

                // ✅ Recalculate ONLY the current month's payment (if exists)
                $this->recalculateCurrentMonthPayment($resident, $newRent);
            }
            // Never rewrite historical fields during a profile edit.
            foreach (['status', 'joining_date', 'vacate_date', 'rent_amount', 'hostel_id'] as $field) {
                unset($data[$field]);
            }
            if ($vacateChanged || $closingStay) {
                $data['vacate_date'] = $newVacateDate;
                $data['status'] = 'VACATED';
            }
            $data['hostel_id'] = $resident->hostel_id;
            $room = Room::whereKey($data['room_id'])->where('hostel_id', $data['hostel_id'])->first();
            $bed = Bed::whereKey($data['bed_id'])->lockForUpdate()->first();
            if (!$room || !$bed || $bed->room_id != $room->id || ($resident->status === 'ACTIVE' && (($bed->id != $resident->bed_id && $bed->status !== 'VACANT') || Resident::where('bed_id', $bed->id)->where('status', 'ACTIVE')->where('id', '!=', $resident->id)->exists()))) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Invalid or unavailable bed allocation.'], 422);
            }


            if ($request->hasFile('profile_image')) {
                $oldFiles[] = $resident->profile_image;
                $data['profile_image'] = $this->saveFile($request->file('profile_image'), 'profile');
                $newFiles[] = $data['profile_image'];
            }
            if ($request->hasFile('aadhar_document')) {
                $oldFiles[] = $resident->aadhar_document;
                $data['aadhar_document'] = $this->saveFile($request->file('aadhar_document'), 'aadhar');
                $newFiles[] = $data['aadhar_document'];
            }
            if ($request->hasFile('application_document')) {
                $oldFiles[] = $resident->application_document;
                $data['application_document'] = $this->saveFile($request->file('application_document'), 'application');
                $newFiles[] = $data['application_document'];
            }

            $data['biometric_access'] = $request->has('biometric_access') ? $request->boolean('biometric_access') : $resident->biometric_access;
            $data['deposit_amount']   = $data['deposit_amount'] ?? $resident->deposit_amount;

            $resident->update($data);

            if ($oldBedId != $resident->bed_id) {
                $this->markBedVacant($oldBedId);
                $this->markBedOccupied($resident->bed_id);
                $this->updateRoomStatus($oldRoomId);
                $this->updateRoomStatus($resident->room_id);
            }

            if ($oldStatus !== $resident->status) {
                if ($resident->status === 'VACATED') {
                    $this->markBedVacant($resident->bed_id);
                    $this->updateRoomStatus($resident->room_id);
                } else {
                    $this->markBedOccupied($resident->bed_id);
                    $this->updateRoomStatus($resident->room_id);
                }
            }

            DB::commit();
            foreach ($oldFiles as $file) {
                try { $this->deleteFile($file); } catch (\Throwable $e) { report($e); }
            }

            return response()->json([
                'success' => true,
                'message' => 'Resident updated successfully!',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            foreach ($newFiles as $file) {
                try { $this->deleteFile($file); } catch (\Throwable $cleanup) { report($cleanup); }
            }
            report($e);
           return response()->json([
    'success' => false,
    'message' => 'Failed to update resident.',
    'error' => config('app.debug')
        ? $e->getMessage()
        : 'Internal server error.',
    'line' => config('app.debug')
        ? $e->getLine()
        : null,
], 500);
        }
    }

    /* =========================================================
     |  ✅ NEW: Recalculate CURRENT month payment only
     |  When resident rent changes, only the current month's
     |  payment is updated. Historical months are never touched.
     ========================================================= */

    private function recalculateCurrentMonthPayment(Resident $resident, float $newRent): void
    {
        $payment = $resident->payments()
            ->where('month', now()->month)
            ->where('year', now()->year)
            ->lockForUpdate()
            ->first();

        if (!$payment) {
            return; // No current-month payment yet — nothing to recalculate
        }

        $gross = (int) round($newRent * 100)
               + (int) round((float) $payment->fine_amount * 100);
        $discountPaise = (int) round((float) $payment->discount_amount * 100);
        $paidPaise = (int) round((float) $payment->cash_paid_amount * 100)
                   + (int) round((float) $payment->upi_paid_amount * 100);

        $balancePaise = max(0, $gross - $discountPaise - $paidPaise);
        $balance = $balancePaise / 100;

        $status = $balancePaise === 0
            ? 'PAID'
            : ($paidPaise > 0 ? 'PARTIAL' : 'PENDING');

        $payment->update([
            'rent_amount'    => $newRent,
            'balance_amount' => $balance,
            'status'         => $status,
        ]);
    }

    /* =========================================================
     |  VACATE
     ========================================================= */

    public function vacate($id)
    {
        try {
            $resident = Resident::findOrFail($id);

            if (!auth()->user()->hasAccessToHostel($resident->hostel_id)) {
                return response()->json(['success' => false, 'message' => 'No access'], 403);
            }

            if ($resident->status === 'VACATED') {
                return response()->json(['success' => false, 'message' => 'Already vacated'], 400);
            }

            DB::beginTransaction();
            $resident = Resident::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($resident->status !== 'ACTIVE') {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Already vacated'], 422);
            }
            app(ResidentStayService::class)->closeStay($resident, now()->toDateString());

            $resident->update([
                'status'      => 'VACATED',
                'vacate_date' => now()->format('Y-m-d'),
            ]);

            $this->markBedVacant($resident->bed_id);
            $this->updateRoomStatus($resident->room_id);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => $resident->name . ' has been vacated.',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /* =========================================================
     |  REACTIVATE
     ========================================================= */

    public function reactivate($id)
    {
        DB::beginTransaction();

        try {
            $resident = Resident::where('id', $id)
                ->lockForUpdate()
                ->firstOrFail();

            // Check hostel access
            if (!auth()->user()->hasAccessToHostel($resident->hostel_id)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'No access',
                ], 403);
            }

            // Already active check
            if ($resident->status === 'ACTIVE') {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Resident is already active.',
                ], 400);
            }

            // Check bed availability
            $bed = Bed::where('id', $resident->bed_id)
                ->lockForUpdate()
                ->first();

            if (!$bed || $bed->status !== 'VACANT' || Resident::where('bed_id', $bed->id)->where('status', 'ACTIVE')->exists()) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Cannot reactivate — bed is no longer vacant.',
                ], 400);
            }

            // Create a new stay history when reactivating
            $stayService = app(\App\Services\ResidentStayService::class);

            $stayService->createNewStay(
                $resident,
                now()->toDateString()
            );

            // Update resident status
            $resident->update([
                'status'      => 'ACTIVE',
                'vacate_date' => null,
            ]);

            // Update bed status
            $this->markBedOccupied($resident->bed_id);

            // Update room status
            $this->updateRoomStatus($resident->room_id);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => $resident->name . ' has been reactivated successfully.',
            ]);
        } catch (\Throwable $e) {

            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

   public function destroy($id)
{
    $files = [];

    try {

        DB::beginTransaction();

        $resident = Resident::whereKey($id)
            ->lockForUpdate()
            ->first();

        // Check resident exists
        if (!$resident) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Resident not found.',
            ], 404);
        }

        // Check admin permission
        if (!auth()->user()->isAdmin()) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Only admin can delete residents.',
            ], 403);
        }

        // Check hostel access
        if (!auth()->user()->hasAccessToHostel(
            $resident->hostel_id
        )) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'No access to this hostel.',
            ], 403);
        }

        // Check payment history
        if ($resident->payments()->exists()) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Cannot delete resident. Payment history exists. Use Vacate instead.',
            ], 422);
        }

        // Check advance / deposit transaction history
        $hasDepositHistory = DB::table(
            'resident_deposit_transactions'
        )
            ->where('resident_id', $resident->id)
            ->exists();

        if ($hasDepositHistory) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Cannot delete resident. Deposit transaction history exists.',
            ], 422);
        }

        // Save allocated bed and room
        $bedId = $resident->bed_id;
        $roomId = $resident->room_id;

        // Save uploaded file names
        $files = [
            $resident->profile_image,
            $resident->aadhar_document,
            $resident->application_document,
        ];

        // Lock bed
        if ($bedId) {
            Bed::whereKey($bedId)
                ->lockForUpdate()
                ->first();
        }

        // Delete all resident stay history
        $resident->stays()->delete();

        // Delete resident
        if (!$resident->delete()) {
            throw new \RuntimeException(
                'Resident deletion failed.'
            );
        }

        // Release bed safely
        if ($bedId) {
            $this->markBedVacant($bedId);
        }

        // Update room status
        if ($roomId) {
            $this->updateRoomStatus($roomId);
        }

        DB::commit();

    } catch (\Throwable $e) {

        DB::rollBack();

        report($e);

        return response()->json([
            'success' => false,
            'message' => 'Failed to delete resident.',
        ], 500);
    }

    // Delete files after successful database commit
    foreach ($files as $file) {
        try {
            $this->deleteFile($file);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    return response()->json([
        'success' => true,
        'message' => 'Resident and stay history deleted successfully.',
    ]);
}

    /* =========================================================
     |  REGENERATE EMPLOYEE CODE
     ========================================================= */

    public function regenerateEmployeeCode($id)
    {
        try {
            $resident = Resident::findOrFail($id);

            if (!auth()->user()->hasAccessToHostel($resident->hostel_id)) {
                return response()->json(['success' => false, 'message' => 'No access'], 403);
            }

            $code = $this->generateEmployeeCode($resident->hostel_id, $resident->id);
            $code = $this->ensureUniqueEmployeeCode($code, $resident->id);

            $resident->update(['employee_code' => $code]);

            return response()->json([
                'success'       => true,
                'message'       => 'Employee code regenerated.',
                'employee_code' => $code,
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function regenerateAllEmployeeCodes()
    {
        try {
            $residents = Resident::all();
            $count     = 0;

            DB::beginTransaction();

            foreach ($residents as $resident) {
                $code = $this->generateEmployeeCode($resident->hostel_id, $resident->id);
                $code = $this->ensureUniqueEmployeeCode($code, $resident->id);
                $resident->update(['employee_code' => $code]);
                $count++;
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => "Regenerated {$count} employee codes.",
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /* =========================================================
     |  VACANCY REPORT
     ========================================================= */

    public function vacancyReport(Request $request)
    {
        $user = auth()->user();

        $roomQuery = Room::with(['hostel', 'beds.resident'])
            ->orderBy('hostel_id')
            ->orderByRaw('CAST(room_no AS UNSIGNED) ASC');

        if (!$user->isAdmin()) {
            $roomQuery->whereIn('hostel_id', $user->hostel_ids ?? []);
        }

        if ($request->filled('hostel_id')) {
            $roomQuery->where('hostel_id', $request->hostel_id);
        }

        if ($request->filled('room_no')) {
            $roomQuery->where('room_no', 'LIKE', '%' . $request->room_no . '%');
        }

        $rooms = $roomQuery->get();

        $rows         = [];
        $totalRooms   = 0;
        $totalBeds    = 0;
        $occupiedBeds = 0;
        $vacantBeds   = 0;
        $fullyOccupied = 0;
        $partialOccupied = 0;
        $fullyVacant  = 0;

        foreach ($rooms as $room) {
            $beds = $room->beds;

            if ($request->filled('bed_no')) {
                $bedNo = $request->bed_no;
                $beds = $beds->filter(function ($b) use ($bedNo) {
                    return stripos($b->bed_no, $bedNo) !== false;
                });
            }

            if ($request->filled('search')) {
                $search = strtolower($request->search);
                $beds = $beds->filter(function ($b) use ($search) {
                    if (!$b->resident) return false;
                    return stripos($b->resident->name, $search) !== false
                        || stripos($b->resident->resident_code, $search) !== false;
                });
            }

            $roomTotalBeds    = $room->beds->count();
            $roomOccupied     = $room->beds->where('status', 'OCCUPIED')->count();
            $roomVacant       = $roomTotalBeds - $roomOccupied;
            $roomStatus       = $roomOccupied === 0 ? 'VACANT'
                : ($roomVacant === 0 ? 'FULL' : 'PARTIAL');

            if ($request->filled('status') && $request->status !== $roomStatus) {
                continue;
            }

            if ($beds->isEmpty()) {
                continue;
            }

            $totalRooms++;
            $totalBeds    += $roomTotalBeds;
            $occupiedBeds += $roomOccupied;
            $vacantBeds   += $roomVacant;

            if ($roomStatus === 'FULL')    $fullyOccupied++;
            if ($roomStatus === 'PARTIAL') $partialOccupied++;
            if ($roomStatus === 'VACANT')  $fullyVacant++;

            $bedRows = [];
            foreach ($beds as $bed) {
                $bedRows[] = [
                    'bed_no'        => $bed->bed_no,
                    'bed_type'      => $bed->bed_type,
                    'status'        => $bed->status,
                    'resident_name' => $bed->resident->name ?? null,
                    'resident_code' => $bed->resident->resident_code ?? null,
                    'phone'         => $bed->resident->phone ?? null,
                ];
            }

            $rows[] = [
                'hostel_name'    => $room->hostel->hostel_name ?? 'N/A',
                'room_no'        => $room->room_no,
                'room_status'    => $roomStatus,
                'total_beds'     => $roomTotalBeds,
                'occupied_count' => $roomOccupied,
                'vacant_count'   => $roomVacant,
                'beds'           => $bedRows,
            ];
        }

        $occupancyRate = $totalBeds > 0
            ? round(($occupiedBeds / $totalBeds) * 100, 1)
            : 0;

        return response()->json([
            'success' => true,
            'rows'    => $rows,
            'summary' => [
                'total_rooms'       => $totalRooms,
                'total_beds'        => $totalBeds,
                'occupied_beds'     => $occupiedBeds,
                'vacant_beds'       => $vacantBeds,
                'fully_occupied'    => $fullyOccupied,
                'partial_occupied'  => $partialOccupied,
                'fully_vacant'      => $fullyVacant,
                'occupancy_rate'    => $occupancyRate,
            ],
        ]);
    }



    /* =========================================================
     |  EXPORTS
     ========================================================= */

    public function exportExcel(Request $request)
    {
        $residents = $this->buildFilteredQuery($request)->get();

        $filename = 'residents_' . date('Ymd_His') . '.csv';

        $headers = [
            'Content-Type'        => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ];

        $callback = function () use ($residents) {
            $file = fopen('php://output', 'w');

            fputcsv($file, [
                'Code',
                'Name',
                'Phone',
                'Parent Phone',
                'Email',
                'Hostel',
                'Room',
                'Bed',
                'Joining Date',
                'Vacate Date',
                'Rent',
                'Deposit',
                'Food',
                'Status',
            ]);

            foreach ($residents as $r) {
                fputcsv($file, [
                    $r->resident_code,
                    $r->name,
                    $r->phone,
                    $r->parentsphone,
                    $r->email,
                    $r->hostel->hostel_name ?? '',
                    $r->room->room_no ?? '',
                    $r->bed->bed_no ?? '',
                    $r->joining_date ? $r->joining_date->format('Y-m-d') : '',
                    $r->vacate_date ? $r->vacate_date->format('Y-m-d') : '',
                    $r->rent_amount,
                    $r->deposit_amount,
                    $r->food_status,
                    $r->status,
                ]);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function exportPdf(Request $request)
    {
        $residents = $this->buildFilteredQuery($request)->get();

        $pdf = Pdf::loadView('admin.residents.pdf', compact('residents'))
            ->setPaper('a4', 'landscape');

        return $pdf->download('residents_' . date('Ymd_His') . '.pdf');
    }

    public function exportVacancyExcel(Request $request)
    {
        $data = $this->vacancyReport($request)->getData(true);

        $filename = 'vacancy_' . date('Ymd_His') . '.csv';

        $headers = [
            'Content-Type'        => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ];

        $callback = function () use ($data) {
            $file = fopen('php://output', 'w');

            fputcsv($file, [
                'Hostel',
                'Room',
                'Room Status',
                'Total Beds',
                'Occupied',
                'Vacant',
                'Bed',
                'Bed Type',
                'Bed Status',
                'Resident',
                'Resident Code',
                'Phone',
            ]);

            foreach ($data['rows'] as $room) {
                foreach ($room['beds'] as $bed) {
                    fputcsv($file, [
                        $room['hostel_name'],
                        $room['room_no'],
                        $room['room_status'],
                        $room['total_beds'],
                        $room['occupied_count'],
                        $room['vacant_count'],
                        $bed['bed_no'],
                        $bed['bed_type'],
                        $bed['status'],
                        $bed['resident_name'] ?? '',
                        $bed['resident_code'] ?? '',
                        $bed['phone'] ?? '',
                    ]);
                }
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function exportVacancyPdf(Request $request)
    {
        $data = $this->vacancyReport($request)->getData(true);

        $pdf = Pdf::loadView('admin.residents.vacancy-pdf', ['data' => $data])
            ->setPaper('a4', 'landscape');

        return $pdf->download('vacancy_' . date('Ymd_His') . '.pdf');
    }

    /* =========================================================
     |  HELPERS
     ========================================================= */

    protected function generateResidentCode(): string
    {
        $last = Resident::orderBy('id', 'desc')->first();
        $next = $last ? $last->id + 1 : 1;

        do {
            $code = 'RES' . str_pad($next, 5, '0', STR_PAD_LEFT);
            $next++;
        } while (Resident::where('resident_code', $code)->exists());

        return $code;
    }

    protected function generateEmployeeCode($hostelId, $residentId): string
    {
        $hostel = Hostel::findOrFail($hostelId);
        $prefix = $hostel->employee_code_prefix ?? 0;

        return (string) ((int) $prefix + (int) $residentId);
    }
    protected function ensureUniqueEmployeeCode($code, $ignoreId = null): string
    {
        $base = $code;
        $i = 1;

        while (true) {
            $q = Resident::where('employee_code', $code);
            if ($ignoreId) $q->where('id', '!=', $ignoreId);
            if (!$q->exists()) break;
            $code = $base . '-' . $i;
            $i++;
        }

        return $code;
    }

    protected function markBedOccupied($bedId)
    {
        if ($bedId) {
            Bed::where('id', $bedId)->update(['status' => 'OCCUPIED']);
        }
    }

    protected function markBedVacant($bedId)
    {
        if ($bedId) {
            Bed::whereKey($bedId)->lockForUpdate()->first();
            if (!Resident::where('bed_id', $bedId)->where('status', 'ACTIVE')->exists()) {
                Bed::whereKey($bedId)->where('status', 'OCCUPIED')->update(['status' => 'VACANT']);
            }
        }
    }

    protected function updateRoomStatus($roomId)
    {
        if (!$roomId) return;

        $room = Room::with('beds')->find($roomId);
        if (!$room) return;

        $total    = $room->beds->count();
        $occupied = $room->beds->where('status', 'OCCUPIED')->count();

        $status = $occupied === 0
            ? 'VACANT'
            : ($occupied === $total ? 'FULL' : 'PARTIAL');

        $room->update(['status' => $status]);
    }

    protected function saveFile($file, $prefix): string
    {
        $dir = public_path('assets/residents');
        if (!File::exists($dir)) {
            File::makeDirectory($dir, 0755, true);
        }

        $name = $prefix . '_' . time() . '_' . uniqid() . '.' . $file->getClientOriginalExtension();
        $file->move($dir, $name);

        return $name;
    }

    protected function deleteFile($filename)
    {
        if (!$filename) return;
        $path = public_path('assets/residents/' . $filename);
        if (File::exists($path)) {
            File::delete($path);
        }
    }
}
