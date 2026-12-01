<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Classroom;
use App\Models\Teacher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ClassroomController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $classrooms = Classroom::with([
            'gradeLevel',
            'academicYear',
            'major',
            'homeroomTeacher.profile',
            'guardianTeachers.profile',
        ])
        ->withCount([
            'enrollments as total_students' => function ($query) {
                $query->where('status', 'active');
            },
        ])
        ->latest()
        ->paginate(10);
        return response()->json([
            'success' => true,
            'message' => 'Daftar kelas berhasil diambil.',
            'data' => $classrooms,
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
        $validated = $request->validate([
            'grade_level_id' => [
                'required',
                'integer',
                'exists:grade_levels,id',
            ],
            'academic_year_id' => [
                'required',
                'integer',
                'exists:academic_years,id',
            ],
            'major_id' => [
                'required',
                'integer',
                'exists:majors,id',
            ],
            'name' => [
                'required',
                'string',
                'max:100',
            ],
            'status' => [
                'required',
                'boolean',
            ],
            'homeroom_teacher_id' => [
                'required',
                'integer',
                'exists:teachers,id',
            ],
            'guardian_teacher_ids' => [
                'required',
                'array',
                'size:2',
            ],
            'guardian_teacher_ids.*' => [
                'required',
                'integer',
                'distinct',
                'exists:teachers,id',
            ],
        ], [
            'grade_level_id.required' => 'Tingkat kelas wajib dipilih.',
            'grade_level_id.exists' => 'Tingkat kelas tidak ditemukan.',
            'academic_year_id.required' => 'Tahun ajaran wajib dipilih.',
            'academic_year_id.exists' => 'Tahun ajaran tidak ditemukan.',
            'major_id.required' => 'Jurusan wajib dipilih.',
            'major_id.exists' => 'Jurusan tidak ditemukan.',
            'name.required' => 'Nama kelas wajib diisi.',
            'status.required' => 'Status kelas wajib dipilih.',
            'status.boolean' => 'Status kelas harus berupa true atau false.',
            'homeroom_teacher_id.required' => 'Wali kelas wajib dipilih.',
            'homeroom_teacher_id.exists' => 'Data wali kelas tidak ditemukan.',
            'guardian_teacher_ids.required' => 'Dua guru wali wajib dipilih.',
            'guardian_teacher_ids.size' => 'Setiap kelas harus memiliki tepat dua guru wali.',
            'guardian_teacher_ids.*.distinct' => 'Guru wali tidak boleh dipilih dua kali.',
            'guardian_teacher_ids.*.exists' => 'Data guru wali tidak ditemukan.',
        ]);

        if (in_array(
            $validated['homeroom_teacher_id'],
            $validated['guardian_teacher_ids']
        )) {
            throw ValidationException::withMessages([
                'guardian_teacher_ids' => [
                    'Wali kelas tidak boleh merangkap sebagai guru wali.',
                ],
            ]);
        }

        try {
            $classroom = DB::transaction(function () use ($validated) {
                $homeroomTeacherId = $validated['homeroom_teacher_id'];
                $guardianTeacherIds = $validated['guardian_teacher_ids'];
                $teacherIds = array_unique([
                    $homeroomTeacherId,
                    ...$guardianTeacherIds,
                ]);

                Teacher::whereIn('id', $teacherIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $guardianIsHomeroom = Classroom::whereIn(
                    'homeroom_teacher_id',
                    $guardianTeacherIds
                )->exists();

                if ($guardianIsHomeroom) {
                    throw ValidationException::withMessages([
                        'guardian_teacher_ids' => [
                            'Guru wali tidak boleh menjadi wali kelas di kelas lain.',
                        ],
                    ]);
                }

                $homeroomIsGuardian = DB::table(
                    'classroom_guardian_teachers'
                )
                    ->where('teacher_id', $homeroomTeacherId)
                    ->exists();

                if ($homeroomIsGuardian) {
                    throw ValidationException::withMessages([
                        'homeroom_teacher_id' => [
                            'Wali kelas tidak boleh menjadi guru wali di kelas lain.',
                        ],
                    ]);
                }

                $classroom = Classroom::create([
                    'grade_level_id' => $validated['grade_level_id'],
                    'academic_year_id' => $validated['academic_year_id'],
                    'major_id' => $validated['major_id'],
                    'name' => $validated['name'],
                    'status' => $validated['status'],
                    'homeroom_teacher_id' => $homeroomTeacherId,
                ]);

                $classroom->guardianTeachers()->sync(
                    $guardianTeacherIds
                );
                return $classroom;
            });

            $classroom->load([
                'gradeLevel',
                'academicYear',
                'major',
                'homeroomTeacher.profile',
                'guardianTeachers.profile',
            ]);
            return response()->json([
                'success' => true,
                'message' => 'Kelas berhasil dibuat.',
                'data' => $classroom,
            ], 201);
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat membuat kelas.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $classroom = Classroom::with([
            'gradeLevel',
            'academicYear',
            'major',
            'homeroomTeacher.profile',
            'guardianTeachers.profile',
            'enrollments.student.profile',
        ])
        ->withCount([
            'enrollments as total_students' => function ($query) {
                $query->where('status', 'active');
            },
        ])
        ->findOrFail($id);
        return response()->json([
            'success' => true,
            'message' => 'Detail kelas berhasil diambil.',
            'data' => $classroom,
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
        $validated = $request->validate([
            'grade_level_id' => ['required', 'integer', 'exists:grade_levels,id'],
            'academic_year_id' => ['required', 'integer', 'exists:academic_years,id'],
            'major_id' => ['required', 'integer', 'exists:majors,id'],
            'name' => ['required', 'string', 'max:100'],
            'status' => ['required', 'boolean'],
            'homeroom_teacher_id' => [
                'required',
                'integer',
                'exists:teachers,id',
            ],
            'guardian_teacher_ids' => [
                'required',
                'array',
                'size:2',
            ],
            'guardian_teacher_ids.*' => [
                'required',
                'integer',
                'distinct',
                'exists:teachers,id',
            ],
        ], [
            'grade_level_id.required' => 'Tingkat kelas wajib dipilih.',
            'grade_level_id.exists' => 'Tingkat kelas tidak ditemukan.',
            'academic_year_id.required' => 'Tahun ajaran wajib dipilih.',
            'academic_year_id.exists' => 'Tahun ajaran tidak ditemukan.',
            'major_id.required' => 'Jurusan wajib dipilih.',
            'major_id.exists' => 'Jurusan tidak ditemukan.',
            'name.required' => 'Nama kelas wajib diisi.',
            'status.required' => 'Status kelas wajib ditentukan.',
            'homeroom_teacher_id.required' => 'Wali kelas wajib dipilih.',
            'homeroom_teacher_id.exists' => 'Data wali kelas tidak ditemukan.',
            'guardian_teacher_ids.required' => 'Guru wali wajib dipilih.',
            'guardian_teacher_ids.array' => 'Format data guru wali tidak valid.',
            'guardian_teacher_ids.size' => 'Kelas harus memiliki tepat 2 guru wali.',
            'guardian_teacher_ids.*.distinct' => 'Guru wali tidak boleh dipilih lebih dari satu kali.',
            'guardian_teacher_ids.*.exists' => 'Salah satu guru wali tidak ditemukan.',
        ]);

        $classroom = DB::transaction(function () use ($validated, $id) {
            $classroom = Classroom::whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();
            $homeroomTeacherId = $validated['homeroom_teacher_id'];
            $guardianTeacherIds = $validated['guardian_teacher_ids'];

            // Wali kelas tidak boleh merangkap sebagai guru wali
            if (in_array($homeroomTeacherId, $guardianTeacherIds)) {
                throw ValidationException::withMessages([
                    'guardian_teacher_ids' => [
                        'Wali kelas tidak boleh merangkap sebagai guru wali.',
                    ],
                ]);
            }

            $teacherIds = array_unique([
                $homeroomTeacherId,
                ...$guardianTeacherIds,
            ]);

            Teacher::whereIn('id', $teacherIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $guardianIsHomeroom = Classroom::whereIn(
                'homeroom_teacher_id',
                $guardianTeacherIds
            )
                ->where('id', '!=', $classroom->id)
                ->exists();

            if ($guardianIsHomeroom) {
                throw ValidationException::withMessages([
                    'guardian_teacher_ids' => [
                        'Guru wali tidak boleh menjadi wali kelas di kelas lain.',
                    ],
                ]);
            }

            $homeroomIsGuardian = DB::table('classroom_guardian_teachers')
                ->where('teacher_id', $homeroomTeacherId)
                ->where('classroom_id', '!=', $classroom->id)
                ->exists();

            if ($homeroomIsGuardian) {
                throw ValidationException::withMessages([
                    'homeroom_teacher_id' => [
                        'Wali kelas tidak boleh menjadi guru wali di kelas lain.',
                    ],
                ]);
            }

            $classroom->update([
                'grade_level_id' => $validated['grade_level_id'],
                'academic_year_id' => $validated['academic_year_id'],
                'major_id' => $validated['major_id'],
                'name' => $validated['name'],
                'status' => $validated['status'],
                'homeroom_teacher_id' => $homeroomTeacherId,
            ]);

            $classroom->guardianTeachers()->sync($guardianTeacherIds);
            return $classroom;
        });

        $classroom->load([
            'gradeLevel',
            'academicYear',
            'major',
            'homeroomTeacher.profile',
            'guardianTeachers.profile',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Data kelas berhasil diperbarui.',
            'data' => $classroom,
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
