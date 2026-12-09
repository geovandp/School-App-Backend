<?php

namespace App\Http\Controllers;

use App\Models\Major;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MajorController extends Controller
{
    private function authorizeRole(Request $request, array $allowedRoles)
    {
        $roleCode = $request->user()->profile?->role?->code;

        if (!in_array($roleCode, $allowedRoles, true)) {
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
            $request, ['admin', 'school_inspector']
        );

        if ($unauthorized) {
            return $unauthorized;
        }

        $majors = Major::query()
        ->withCount('classrooms')
        ->withCount([
            'classrooms as students_count' => function ($query) {
                $query->join(
                    'student_enrollments',
                    'student_enrollments.classroom_id',
                    '=',
                    'classrooms.id'
                )
                ->where('student_enrollments.status', 'active')
                ->selectRaw('COUNT(DISTINCT student_enrollments.student_id)');
            },
        ])
        ->orderBy('name')
        ->paginate(10);

        return response()->json([
            'message' => 'Data jurusan berhasil diambil.',
            'data' => $majors,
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
            $request, ['admin']
        );

        if ($unauthorized) {
            return $unauthorized;
        }

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:50',
                'unique:majors,name',
            ],
        ], [
            'name.required' => 'Nama jurusan wajib diisi.',
            'name.string' => 'Nama jurusan harus berupa teks.',
            'name.max' => 'Nama jurusan maksimal 50 karakter.',
            'name.unique' => 'Nama jurusan sudah terdaftar.',
        ]);

        $major = Major::create($validated);

        return response()->json([
            'message' => 'Jurusan berhasil ditambahkan.',
            'data' => $major,
        ], 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, string $id)
    {
        $unauthorized = $this->authorizeRole(
            $request, ['admin', 'school_inspector']
        );

        if ($unauthorized) {
            return $unauthorized;
        }

        $major = Major::query()
            ->withCount('classrooms')
            ->withCount([
                'classrooms as students_count' => function ($query) {
                    $query->join(
                        'student_enrollments',
                        'student_enrollments.classroom_id',
                        '=',
                        'classrooms.id'
                    )
                    ->where('student_enrollments.status', 'active')
                    ->selectRaw('COUNT(DISTINCT student_enrollments.student_id)');
                },
            ])
            ->find($id);

        if (!$major) {
            return response()->json([
                'message' => 'Data jurusan tidak ditemukan.',
            ], 404);
        }
        return response()->json([
            'message' => 'Detail jurusan berhasil diambil.',
            'data' => $major,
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
            $request, ['admin']
        );

        if ($unauthorized) {
            return $unauthorized;
        }

        $major = Major::find($id);

        if (!$major) {
            return response()->json([
                'message' => 'Data jurusan tidak ditemukan.',
            ], 404);
        }

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:50',
                Rule::unique('majors', 'name')->ignore($major->id),
            ],
        ], [
            'name.required' => 'Nama jurusan wajib diisi.',
            'name.string' => 'Nama jurusan harus berupa teks.',
            'name.max' => 'Nama jurusan maksimal 50 karakter.',
            'name.unique' => 'Nama jurusan sudah digunakan.',
        ]);

        $major->update($validated);

        return response()->json([
            'message' => 'Jurusan berhasil diperbarui.',
            'data' => $major->fresh(),
        ], 200);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }
}
