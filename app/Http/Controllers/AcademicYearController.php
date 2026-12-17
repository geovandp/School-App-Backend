<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;

class AcademicYearController extends Controller
{
    private function authorizeRole(Request $request, array $allowedRoles)
    {
        $roleCode = $request->user()?->profile?->role?->code;
        if (!$roleCode || !in_array($roleCode, $allowedRoles)) {
            return response()->json([
                'message' => 'Anda tidak memiliki akses untuk melakukan tindakan ini.',
            ], 403);
        }
        return null;
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $unauthorized = $this->authorizeRole(
            $request,['admin', 'school_inspector']
        );

        if ($unauthorized) {
            return $unauthorized;
        }

        $academicYears = AcademicYear::query()
            ->withCount('classrooms')
            ->orderByDesc('start_date')
            ->paginate(10);
        return response()->json([
            'message' => 'Data tahun ajaran berhasil diambil.',
            'data' => $academicYears,
        ], 200);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $unauthorized = $this->authorizeRole(
            $request,['admin']
        );

        if ($unauthorized) {
            return $unauthorized;
        }

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:50',
                'unique:academic_years,name',
            ],
            'start_date' => [
                'required',
                'date',
                'unique:academic_years,start_date',
            ],
            'end_date' => [
                'required',
                'date',
                'after:start_date',
            ],
        ], [
            'name.required' => 'Nama tahun ajaran wajib diisi.',
            'name.string' => 'Nama tahun ajaran harus berupa teks.',
            'name.max' => 'Nama tahun ajaran maksimal 50 karakter.',
            'name.unique' => 'Nama tahun ajaran sudah terdaftar.',
            'start_date.required' => 'Tanggal mulai tahun ajaran wajib diisi.',
            'start_date.date' => 'Format tanggal mulai tidak valid.',
            'start_date.unique' => 'Tanggal mulai tahun ajaran sudah digunakan.',
            'end_date.required' => 'Tanggal selesai tahun ajaran wajib diisi.',
            'end_date.date' => 'Format tanggal selesai tidak valid.',
            'end_date.after' => 'Tanggal selesai harus setelah tanggal mulai.',
        ]);

        $academicYear = AcademicYear::create([
            'name' => $validated['name'],
            'start_date' => $validated['start_date'],
            'end_date' => $validated['end_date'],
            'is_active' => false,
        ]);
        $academicYear->loadCount('classrooms');

        return response()->json([
            'message' => 'Tahun ajaran berhasil ditambahkan.',
            'data' => $academicYear,
        ], 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, string $id)
    {
        $unauthorized = $this->authorizeRole(
            $request,['admin', 'school_inspector']
        );

        if ($unauthorized) {
            return $unauthorized;
        }

        $academicYear = AcademicYear::withCount('classrooms')
            ->find($id);
        if (!$academicYear) {
            return response()->json([
                'message' => 'Data tahun ajaran tidak ditemukan.',
            ], 404);
        }
        return response()->json([
            'message' => 'Detail tahun ajaran berhasil diambil.',
            'data' => $academicYear,
        ], 200);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $unauthorized = $this->authorizeRole(
            $request,['admin']
        );

        if ($unauthorized) {
            return $unauthorized;
        }

        $academicYear = AcademicYear::find($id);
        if (!$academicYear) {
            return response()->json([
                'message' => 'Data tahun ajaran tidak ditemukan.',
            ], 404);
        }

        $validated = $request->validate([
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:50',
                Rule::unique('academic_years', 'name')
                    ->ignore($academicYear->id),
            ],
            'start_date' => [
                'sometimes',
                'required',
                'date',
                Rule::unique('academic_years', 'start_date')
                    ->ignore($academicYear->id),
            ],
            'end_date' => [
                'sometimes',
                'required',
                'date',
                'after:start_date',
            ],
        ], [
            'name.required' => 'Nama tahun ajaran wajib diisi.',
            'name.string' => 'Nama tahun ajaran harus berupa teks.',
            'name.max' => 'Nama tahun ajaran maksimal 50 karakter.',
            'name.unique' => 'Nama tahun ajaran sudah digunakan.',
            'start_date.required' => 'Tanggal mulai tahun ajaran wajib diisi.',
            'start_date.date' => 'Format tanggal mulai tidak valid.',
            'start_date.unique' => 'Tanggal mulai tahun ajaran sudah digunakan.',
            'end_date.required' => 'Tanggal selesai tahun ajaran wajib diisi.',
            'end_date.date' => 'Format tanggal selesai tidak valid.',
            'end_date.after' => 'Tanggal selesai harus setelah tanggal mulai.',
        ]);

        if (empty($validated)) {
            return response()->json([
                'message' => 'Tidak ada data yang diperbarui.',
            ], 422);
        }

        $startDate = $validated['start_date']
            ?? $academicYear->start_date->toDateString();
        $endDate = $validated['end_date']
            ?? $academicYear->end_date->toDateString();
        if ($endDate <= $startDate) {
            return response()->json([
                'message' => 'Tanggal selesai harus setelah tanggal mulai.',
            ], 422);
        }

        $academicYear->update($validated);
        $academicYear->loadCount('classrooms');

        return response()->json([
            'message' => 'Data tahun ajaran berhasil diperbarui.',
            'data' => $academicYear,
        ], 200);
    }

    
/**
 * Mengaktifkan atau menonaktifkan tahun ajaran.
 */
    public function setActive(Request $request, string $id)
    {
        $unauthorized = $this->authorizeRole(
            $request,['admin']
        );

        if ($unauthorized) {
            return $unauthorized;
        }

        $validated = $request->validate([
            'is_active' => [
                'required',
                'boolean',
            ],
        ], [
            'is_active.required' => 'Status tahun ajaran wajib ditentukan.',
            'is_active.boolean' => 'Status tahun ajaran harus berupa true atau false.',
        ]);

        return DB::transaction(function () use ($id, $validated) {
            $academicYear = AcademicYear::whereKey($id)
                ->lockForUpdate()
                ->first();
            if (!$academicYear) {
                return response()->json([
                    'message' => 'Data tahun ajaran tidak ditemukan.',
                ], 404);
            }

            $isActive = (bool) $validated['is_active'];

            if ($academicYear->is_active === $isActive) {
                return response()->json([
                    'message' => $isActive
                        ? 'Tahun ajaran tersebut sudah aktif.'
                        : 'Tahun ajaran tersebut sudah nonaktif.',
                    'data' => $academicYear->loadCount('classrooms'),
                ], 200);
            }

            if ($isActive) {
                AcademicYear::where('is_active', true)
                    ->where('id', '!=', $academicYear->id)
                    ->update([
                        'is_active' => false,
                    ]);
                $academicYear->is_active = true;
            } else {
                $academicYear->is_active = false;
            }

            $academicYear->save();
            $academicYear->loadCount('classrooms');
            return response()->json([
                'message' => $isActive
                    ? 'Tahun ajaran berhasil diaktifkan.'
                    : 'Tahun ajaran berhasil dinonaktifkan.',
                'data' => $academicYear,
            ], 200);
        });
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, string $id)
    {
        $unauthorized = $this->authorizeRole(
            $request,['admin']
        );

        if ($unauthorized) {
            return $unauthorized;
        }

        $academicYear = AcademicYear::withCount('classrooms')->find($id);
        if (!$academicYear) {
            return response()->json([
                'message' => 'Data tahun ajaran tidak ditemukan.',
            ], 404);
        }
        if ($academicYear->is_active) {
            return response()->json([
                'message' => 'Tahun ajaran yang sedang aktif tidak dapat dihapus.',
            ], 422);
        }

        if ($academicYear->classrooms_count > 0) {
            return response()->json([
                'message' => 'Tahun ajaran tidak dapat dihapus karena masih digunakan oleh '
                    . $academicYear->classrooms_count
                    . ' kelas.',
                'total_classrooms' => $academicYear->classrooms_count,
            ], 422);
        }
        $academicYear->delete();

        return response()->json([
            'message' => 'Data tahun ajaran berhasil dihapus.',
        ], 200);
    }
}
