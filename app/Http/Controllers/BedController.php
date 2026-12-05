<?php

namespace App\Http\Controllers;

use App\Models\Bed;
use App\Models\Room;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;

class BedController extends Controller
{
    /**
     * Display bed management page
     */
    public function index()
    {
        $user = auth()->user();

        $query = Bed::with(['room.hostel', 'room.roomType', 'residents'])
            ->orderBy('created_at', 'desc');

        if (!$user->isAdmin()) {
            $query->whereHas('room', function ($q) use ($user) {
                $q->whereIn('hostel_id', $user->hostel_ids ?? []);
            });
        }

        $beds = $query->get();

        // Rooms for filter dropdown
        $roomQuery = Room::with('hostel')->orderBy('room_no');
        if (!$user->isAdmin()) {
            $roomQuery->whereIn('hostel_id', $user->hostel_ids ?? []);
        }
        $rooms = $roomQuery->get();

        return view('admin.beds.index', compact('beds', 'rooms'));
    }

    /**
     * Store new bed
     */
    public function store(Request $request)
    {
        $this->normalizeBedNumber($request);
        $validator = Validator::make($request->all(), [
            'room_id' => [
                'required', 'exists:rooms,id',
                function ($attr, $value, $fail) {
                    $room = Room::find($value);
                    if ($room && !auth()->user()->hasAccessToHostel($room->hostel_id)) {
                        $fail('You do not have access to this room.');
                    }
                },
            ],
            'bed_no'   => [
                 'bail', 'required', 'string', 'max:20',
                function ($attribute, $value, $fail) use ($request) {
                    $prefix = $request->input('bed_type') === 'BUNKER' ? 'B-' : 'N-';
                    if (!preg_match('/^' . $prefix . '[1-9][0-9]*$/D', $value)) {
                        $fail('Bed number must follow ' . $prefix . '1 format.');
                    }
                },
                \Illuminate\Validation\Rule::unique('beds')->where(function ($q) use ($request) {
                    return $q->where('room_id', $request->room_id);
                })
            ],
            'bed_type' => 'required|in:NORMAL,BUNKER',
            'status'   => 'required|in:VACANT,BLOCKED',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors'  => $validator->errors()
            ], 422);
        }

        try {
            DB::beginTransaction();
            $room = Room::whereKey($request->room_id)->lockForUpdate()->firstOrFail();
            abort_unless(auth()->user()->hasAccessToHostel($room->hostel_id), 403);
            if ($room->roomType->sharing_count > 0 && $room->beds()->count() >= $room->roomType->sharing_count) {
                DB::rollBack();
                return response()->json(['success'=>false,'message'=>'Room capacity reached. Change room type first.'],422);
            }
            if ($room->beds()->where('bed_no', $request->bed_no)->exists()) {
                DB::rollBack();
                return response()->json(['success' => false, 'errors' => ['bed_no' => ['Bed number already exists in this room.']]], 422);
            }
            $bed = Bed::create($validator->validated());
            $bed->load(['room.hostel', 'room.roomType']);

            // Update room cot counts
            $this->syncRoomCotCounts($bed->room);
            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Bed created successfully!',
                'bed'     => $bed
            ]);
        } catch (\Exception $e) {
            if (DB::transactionLevel() > 0) DB::rollBack();
            report($e);
            return response()->json([
                'success' => false,
                'message' => 'Failed to create bed'
            ], 500);
        }
    }

    /**
     * Get single bed
     */
    public function show($id)
    {
        try {
            $bed = Bed::with(['room.hostel', 'room.roomType', 'residents'])->findOrFail($id);

            if (!auth()->user()->hasAccessToHostel($bed->room->hostel_id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'You do not have access to this bed.'
                ], 403);
            }

            return response()->json([
                'success' => true,
                'bed'     => $bed
            ]);
        } catch (\Exception $e) {
            if (DB::transactionLevel() > 0) DB::rollBack();
            report($e);
            return response()->json([
                'success' => false,
                'message' => 'Bed not found'
            ], 404);
        }
    }

    /**
     * Update bed
     */
    public function update(Request $request, $id)
    {
        $this->normalizeBedNumber($request);
        $bed = Bed::with('room')->findOrFail($id);

        if (!auth()->user()->hasAccessToHostel($bed->room->hostel_id)) {
            return response()->json([
                'success' => false,
                'message' => 'You do not have access to this bed.'
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'bed_no'   => [
                 'bail', 'required', 'string', 'max:20',
                function ($attribute, $value, $fail) use ($request) {
                    $prefix = $request->input('bed_type') === 'BUNKER' ? 'B-' : 'N-';
                    if (!preg_match('/^' . $prefix . '[1-9][0-9]*$/D', $value)) {
                        $fail('Bed number must follow ' . $prefix . '1 format.');
                    }
                },
                \Illuminate\Validation\Rule::unique('beds')->where(function ($q) use ($bed) {
                    return $q->where('room_id', $bed->room_id);
                })->ignore($id)
            ],
            'bed_type' => 'required|in:NORMAL,BUNKER',
            'status'   => 'required|in:VACANT,OCCUPIED,BLOCKED',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors'  => $validator->errors()
            ], 422);
        }

        // Prevent marking OCCUPIED bed as VACANT manually if resident exists
        if ($bed->status === 'OCCUPIED' && $request->status !== 'OCCUPIED') {
            if ($bed->residents()->where('status', 'ACTIVE')->count() > 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot change status. Resident is assigned to this bed.'
                ], 422);
            }
        }

        try {
            DB::beginTransaction();
            Room::whereKey($bed->room_id)->lockForUpdate()->firstOrFail();
            $bed = Bed::whereKey($id)->lockForUpdate()->firstOrFail();
            $active = $bed->residents()->where('status','ACTIVE')->exists();
            if ($active !== ($request->status === 'OCCUPIED') || ($bed->residents()->exists() && $bed->bed_type !== $request->bed_type)) {
                DB::rollBack();
                return response()->json(['success'=>false,'message'=>'Status must match active allocation; historical bed type cannot be changed.'],422);
            }
            if (Bed::where('room_id', $bed->room_id)->where('bed_no', $request->bed_no)->where('id', '!=', $bed->id)->exists()) {
                DB::rollBack();
                return response()->json(['success' => false, 'errors' => ['bed_no' => ['Bed number already exists in this room.']]], 422);
            }
            $bed->update($validator->validated());
            $bed->load(['room.hostel', 'room.roomType']);

            $this->syncRoomCotCounts($bed->room);
            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Bed updated successfully!',
                'bed'     => $bed
            ]);
        } catch (\Exception $e) {
            if (DB::transactionLevel() > 0) DB::rollBack();
            report($e);
            return response()->json([
                'success' => false,
                'message' => 'Failed to update bed'
            ], 500);
        }
    }

    /**
     * Delete bed
     */
    public function destroy($id)
    {
        try {
            $bed = Bed::with('room')->findOrFail($id);

            if (!auth()->user()->hasAccessToHostel($bed->room->hostel_id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'You do not have access to this bed.'
                ], 403);
            }

            // Cannot delete occupied bed
            if ($bed->status === 'OCCUPIED') {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot delete occupied bed. Remove resident first.'
                ], 422);
            }

            // Cannot delete if residents reference it
            if ($bed->residents()->count() > 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot delete bed. Residents are associated with it.'
                ], 422);
            }

            DB::beginTransaction();
            $room = Room::whereKey($bed->room_id)->lockForUpdate()->firstOrFail();
            $bed = Bed::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($bed->status !== 'VACANT' || $bed->residents()->exists() || $room->beds()->count() <= 1 || $room->roomType->sharing_count > 0) {
                DB::rollBack();
                return response()->json(['success'=>false,'message'=>'Bed cannot be deleted. Use room capacity edit or unblock unused bed first.'],422);
            }
            $bed->delete();

            // Sync cot counts after deletion
            $this->syncRoomCotCounts($room);
            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Bed deleted successfully!'
            ]);
        } catch (\Exception $e) {
            if (DB::transactionLevel() > 0) DB::rollBack();
            report($e);
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete bed'
            ], 500);
        }
    }

    /**
     * Toggle bed status
     */
    public function toggleStatus($id)
    {
        try {
            $bed = Bed::with('room')->findOrFail($id);

            if (!auth()->user()->hasAccessToHostel($bed->room->hostel_id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'You do not have access to this bed.'
                ], 403);
            }

            // Cycle: VACANT → BLOCKED → VACANT (can't manually set OCCUPIED)
            if ($bed->status === 'OCCUPIED') {
                return response()->json([
                    'success' => false,
                    'message' => 'Occupied bed status is managed by residents.'
                ], 422);
            }

            DB::beginTransaction();
            Room::whereKey($bed->room_id)->lockForUpdate()->firstOrFail();
            $bed = Bed::whereKey($id)->lockForUpdate()->firstOrFail();
            if (!in_array($bed->status,['VACANT','BLOCKED'],true) || $bed->residents()->where('status','ACTIVE')->exists()) {
                DB::rollBack();
                return response()->json(['success'=>false,'message'=>'Bed has an active allocation or invalid status.'],422);
            }
            $bed->status = $bed->status === 'VACANT' ? 'BLOCKED' : 'VACANT';
            $bed->save();
            $this->syncRoomCotCounts($bed->room);
            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Bed status updated!',
                'status'  => $bed->status
            ]);
        } catch (\Exception $e) {
            if (DB::transactionLevel() > 0) DB::rollBack();
            report($e);
            return response()->json([
                'success' => false,
                'message' => 'Failed to update status'
            ], 500);
        }
    }

    protected function normalizeBedNumber(Request $request): void
    {
        $type = $request->input('bed_type');
        $number = $request->input('bed_no');
        if (!in_array($type, ['NORMAL', 'BUNKER'], true) || (!is_string($number) && !is_int($number))) {
            return;
        }
        if (preg_match('/^(?:[NB]-)?([1-9][0-9]*)$/D', strtoupper(trim((string) $number)), $matches)) {
            $request->merge(['bed_no' => ($type === 'BUNKER' ? 'B-' : 'N-') . $matches[1]]);
        }
    }

    /**
     * Sync room's normal + bunker cot counts based on actual beds
     */
    protected function syncRoomCotCounts(Room $room): void
    {
        $normal = $room->beds()->where('bed_type', 'NORMAL')->count();
        $bunker = $room->beds()->where('bed_type', 'BUNKER')->count();

        $room->update([
            'normal_cot_count' => $normal,
            'bunker_cot_count' => $bunker,
            'status' => ($occupied = $room->beds()->where('status','OCCUPIED')->count()) === 0 ? 'VACANT' : ($occupied >= $normal + $bunker ? 'FULL' : 'PARTIAL'),
        ]);
    }
}
