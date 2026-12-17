<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Models\StudentEnrollment;
use App\Models\Student;
use App\Models\Classroom;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;

class StudentEnrollmentController extends Controller
{
    private function authorizeRole(Request $request, array $allowedRoles)
    {
        $roleCode = $request->user()->profile?->role?->code;
        if (!in_array($roleCode, $allowedRoles, true)) {
            return response()->json(['message' => 'Anda tidak memiliki akses untuk melakukan tindakan ini.',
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

        $enrollments = StudentEnrollment::query()
            ->with([
                'student.profile',
                'classroom.gradeLevel',
                'classroom.major',
                'classroom.academicYear',
            ])
            ->orderByDesc('enrollment_date')
            ->paginate(10);
        return response()->json([
            'message' => 'Data penempatan murid berhasil diambil.',
            'data' => $enrollments,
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
            'student_id' => [
                'required',
                'integer',
                'exists:students,id',
            ],
            'classroom_id' => [
                'required',
                'integer',
                'exists:classrooms,id',
            ],
            'enrollment_date' => [
                'required',
                'date',
            ],
            'notes' => [
                'nullable',
                'string',
            ],
        ], [
            'student_id.required' => 'Murid wajib dipilih.',
            'student_id.exists' => 'Data murid tidak ditemukan.',
            'classroom_id.required' => 'Kelas wajib dipilih.',
            'classroom_id.exists' => 'Data kelas tidak ditemukan.',
            'enrollment_date.required' => 'Tanggal masuk kelas wajib diisi.',
            'enrollment_date.date' => 'Format tanggal masuk tidak valid.',
            'notes.string' => 'Catatan harus berupa teks.',
        ]);

        return DB::transaction(function () use ($validated) {
            $student = Student::whereKey($validated['student_id'])
                ->lockForUpdate()
                ->first();
            if (!$student) {
                return response()->json([
                    'message' => 'Data murid tidak ditemukan.',
                ], 404);
            }

            $student->load('profile.role');
            if ($student->profile?->role?->code !== 'student') {
                return response()->json([
                    'message' => 'Hanya murid dengan role student yang dapat ditempatkan ke kelas.',
                ], 422);
            }

            $classroom = Classroom::with([
                'gradeLevel',
                'academicYear',
            ])
                ->whereKey($validated['classroom_id'])
                ->lockForUpdate()
                ->first();
            if (!$classroom) {
                return response()->json([
                    'message' => 'Data kelas tidak ditemukan.',
                ], 404);
            }
            if (!$classroom->status) {
                return response()->json([
                    'message' => 'Murid tidak dapat dimasukkan ke kelas yang tidak aktif.',
                ], 422);
            }
            if (!$classroom->gradeLevel || !$classroom->academicYear) {
                return response()->json([
                    'message' => 'Data tingkat kelas atau tahun akademik tidak valid.',
                ], 422);
            }

            $enrollmentDate = $validated['enrollment_date'];
            if (
                $enrollmentDate < $classroom->academicYear->start_date->format('Y-m-d') ||
                $enrollmentDate > $classroom->academicYear->end_date->format('Y-m-d')
            ) {
                return response()->json([
                    'message' => 'Tanggal penempatan harus berada dalam rentang tahun akademik yang dipilih.',
                ], 422);
            }

            $hasEnrollmentHistory = StudentEnrollment::where(
                'student_id',
                $student->id
            )->exists();

            if ($hasEnrollmentHistory) {
                return response()->json([
                    'message' => 'Murid sudah memiliki riwayat penempatan. Gunakan proses pemindahan, kenaikan kelas, atau tinggal kelas sesuai kebutuhan.',
                ], 409);
            }

            $enrollment = StudentEnrollment::create([
                'student_id' => $student->id,
                'classroom_id' => $classroom->id,
                'enrollment_date' => $validated['enrollment_date'],
                'status' => 'active',
                'exit_date' => null,
                'notes' => $validated['notes'] ?? null,
            ]);
            $enrollment->load([
                'student.profile.role',
                'classroom.gradeLevel',
                'classroom.major',
                'classroom.academicYear',
            ]);
            return response()->json([
                'message' => 'Murid berhasil dimasukkan ke kelas.',
                'data' => $enrollment,
            ], 201);
        });
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id, Request $request)
    {
        $unauthorized = $this->authorizeRole(
            $request, ['admin', 'school_inspector']
        );

        if ($unauthorized) {
            return $unauthorized;
        }

        $enrollment = StudentEnrollment::with([
            'student.profile.role',
            'classroom.gradeLevel',
            'classroom.major',
            'classroom.academicYear',
            'classroom.homeroomTeacher.profile',
            'classroom.guardianTeachers.profile',
        ])->find($id);

        if (!$enrollment) {
            return response()->json([
                'message' => 'Data penempatan murid tidak ditemukan.',
            ], 404);
        }
        return response()->json([
            'message' => 'Detail penempatan murid berhasil diambil.',
            'data' => $enrollment,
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

        $validated = $request->validate([
            'enrollment_date' => [
                'sometimes',
                'required',
                'date',
            ],
            'notes' => [
                'sometimes',
                'nullable',
                'string',
            ],
        ], [
            'enrollment_date.required' => 'Tanggal masuk kelas wajib diisi.',
            'enrollment_date.date' => 'Format tanggal masuk tidak valid.',
            'notes.string' => 'Catatan harus berupa teks.',
        ]);

        if (empty($validated)) {
            return response()->json([
                'message' => 'Tidak ada data yang diperbarui.',
            ], 422);
        }

        return DB::transaction(function () use ($validated, $id) {
            $enrollment = StudentEnrollment::with([
                'classroom.academicYear',
            ])
                ->whereKey($id)
                ->lockForUpdate()
                ->first();
            if (!$enrollment) {
                return response()->json([
                    'message' => 'Data penempatan murid tidak ditemukan.',
                ], 404);
            }
            if ($enrollment->status !== 'active') {
                return response()->json([
                    'message' => 'Hanya penempatan murid dengan status active yang dapat diperbarui.',
                ], 422);
            }

            $hasPendingWithdrawal = $enrollment
                ->withdrawalRequests()
                ->where('status', 'pending')
                ->exists();

            if ($hasPendingWithdrawal) {
                return response()->json([
                    'message' => 'Data penempatan tidak dapat diperbarui karena terdapat pengajuan pengunduran diri yang sedang menunggu persetujuan.',
                ], 409);
            }

            if (isset($validated['enrollment_date'])) {
                $academicYear = $enrollment->classroom->academicYear;
                $enrollmentDate = $validated['enrollment_date'];
                if (
                    $enrollmentDate < $academicYear->start_date->format('Y-m-d') ||
                    $enrollmentDate > $academicYear->end_date->format('Y-m-d')
                ) {
                    return response()->json([
                        'message' => 'Tanggal penempatan harus berada dalam rentang tahun akademik yang dipilih.',
                    ], 422);
                }
            }
            $enrollment->update($validated);
            $enrollment->load([
                'student.profile.role',
                'classroom.gradeLevel',
                'classroom.major',
                'classroom.academicYear',
            ]);
            return response()->json([
                'message' => 'Data penempatan murid berhasil diperbarui.',
                'data' => $enrollment,
            ], 200);
        });
    }


    public function move(Request $request, string $id)
    {
        $unauthorized = $this->authorizeRole($request, ['admin']);

        if ($unauthorized) {
            return $unauthorized;
        }

        $validated = $request->validate([
            'classroom_id' => ['required', 'exists:classrooms,id'],
            'enrollment_date' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
        ], [
            'classroom_id.required' => 'Kelas tujuan wajib dipilih.',
            'classroom_id.exists' => 'Kelas tujuan tidak ditemukan.',
            'enrollment_date.required' => 'Tanggal pemindahan wajib diisi.',
            'enrollment_date.date' => 'Format tanggal pemindahan tidak valid.',
            'notes.string' => 'Catatan harus berupa teks.',
        ]);

        return DB::transaction(function () use ($validated, $id) {
            $enrollment = StudentEnrollment::whereKey($id)
                ->lockForUpdate()
                ->first();
            if (!$enrollment) {
                return response()->json([
                    'message' => 'Data penempatan murid tidak ditemukan.',
                ], 404);
            }
            if ($enrollment->status !== 'active') {
                return response()->json([
                    'message' => 'Hanya penempatan murid yang berstatus active yang dapat dipindahkan.',
                ], 422);
            }

            $student = Student::whereKey($enrollment->student_id)
                ->lockForUpdate()
                ->first();
            if (!$student) {
                return response()->json([
                    'message' => 'Data murid tidak ditemukan.',
                ], 404);
            }

            $sourceClassroom = Classroom::with('academicYear', 'gradeLevel', 'major')
                ->whereKey($enrollment->classroom_id)
                ->lockForUpdate()
                ->first();
            if (!$sourceClassroom || !$sourceClassroom->academicYear) {
                return response()->json([
                    'message' => 'Data kelas asal atau tahun ajarannya tidak ditemukan.',
                ], 422);
            }

            $targetClassroom = Classroom::with('academicYear', 'gradeLevel', 'major')
                ->whereKey($validated['classroom_id'])
                ->lockForUpdate()
                ->first();
            if (!$targetClassroom || !$targetClassroom->academicYear) {
                return response()->json([
                    'message' => 'Data kelas tujuan atau tahun ajarannya tidak ditemukan.',
                ], 422);
            }
            if (!$targetClassroom->status) {
                return response()->json([
                    'message' => 'Kelas tujuan sedang tidak aktif.',
                ], 422);
            }

            if ($sourceClassroom->id === $targetClassroom->id) {
                return response()->json([
                    'message' => 'Murid sudah berada di kelas tersebut.',
                ], 422);
            }

            if (
                $sourceClassroom->academic_year_id !==
                $targetClassroom->academic_year_id
            ) {
                return response()->json([
                    'message' => 'Pemindahan murid hanya dapat dilakukan dalam tahun ajaran yang sama.',
                ], 422);
            }
            if (
                $sourceClassroom->major_id !==
                $targetClassroom->major_id
            ) {
                return response()->json([
                    'message' => 'Pemindahan murid hanya diperbolehkan ke kelas dengan jurusan yang sama.',
                ], 422);
            }
            if (
                $sourceClassroom->grade_level_id !==
                $targetClassroom->grade_level_id
            ) {
                return response()->json([
                    'message' => 'Pemindahan murid hanya diperbolehkan ke kelas dengan tingkat yang sama. Murid tidak diperbolehkan melompati tingkat kelas.',
                ], 422);
            }

            $hasPendingWithdrawal = $enrollment->withdrawalRequests()
                ->where('status', 'pending')
                ->exists();
            if ($hasPendingWithdrawal) {
                return response()->json([
                    'message' => 'Murid memiliki pengajuan pengunduran diri yang masih menunggu persetujuan.',
                ], 409);
            }

            $moveDate = $validated['enrollment_date'];
            $academicYear = $sourceClassroom->academicYear;
            $startDate = $academicYear->start_date->format('Y-m-d');
            $endDate = $academicYear->end_date->format('Y-m-d');

            if ($moveDate < $startDate || $moveDate > $endDate) {
                return response()->json([
                    'message' => 'Tanggal pemindahan harus berada dalam rentang tahun ajaran.',
                ], 422);
            }

            if ($moveDate < $enrollment->enrollment_date->format('Y-m-d')) {
                return response()->json([
                    'message' => 'Tanggal pemindahan tidak boleh lebih awal dari tanggal penempatan sebelumnya.',
                ], 422);
            }

            $hasOtherActiveEnrollment = StudentEnrollment::where(
                    'student_id',
                    $enrollment->student_id
                )
                ->where('status', 'active')
                ->where('id', '!=', $enrollment->id)
                ->whereHas('classroom', function ($query) use ($sourceClassroom) {
                    $query->where(
                        'academic_year_id',
                        $sourceClassroom->academic_year_id
                    );
                })
                ->exists();
            if ($hasOtherActiveEnrollment) {
                return response()->json([
                    'message' => 'Murid sudah memiliki penempatan aktif lain pada tahun ajaran tersebut.',
                ], 409);
            }

            $enrollment->update([
                'status' => 'transferred',
                'exit_date' => $moveDate,
            ]);

            $newEnrollment = StudentEnrollment::create([
                'student_id' => $enrollment->student_id,
                'classroom_id' => $targetClassroom->id,
                'enrollment_date' => $moveDate,
                'status' => 'active',
                'exit_date' => null,
                'notes' => $validated['notes'] ?? null,
            ]);
            $newEnrollment->load([
                'student.profile.role',
                'classroom.gradeLevel',
                'classroom.major',
                'classroom.academicYear',
            ]);
            return response()->json([
                'message' => 'Murid berhasil dipindahkan ke kelas tujuan.',
                'previous_enrollment' => $enrollment,
                'new_enrollment' => $newEnrollment,
            ], 201);
        });
    }


    public function promote(Request $request, $id)
    {
        $unauthorized = $this->authorizeRole($request, ['admin']);

        if ($unauthorized) {
            return $unauthorized;
        }

        $validated = $request->validate([
            'classroom_id' => ['required', 'exists:classrooms,id'],
            'enrollment_date' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
        ], [
            'classroom_id.required' => 'Kelas tujuan wajib dipilih.',
            'classroom_id.exists' => 'Kelas tujuan tidak ditemukan.',
            'enrollment_date.required' => 'Tanggal kenaikan kelas wajib diisi.',
            'enrollment_date.date' => 'Format tanggal kenaikan kelas tidak valid.',
            'notes.string' => 'Catatan harus berupa teks.',
        ]);

        return DB::transaction(function () use ($validated, $id) {
            $enrollment = StudentEnrollment::whereKey($id)
                ->lockForUpdate()
                ->first();
            if (!$enrollment) {
                return response()->json([
                    'message' => 'Data penempatan murid tidak ditemukan.',
                ], 404);
            }
            if ($enrollment->status !== 'active') {
                return response()->json([
                    'message' => 'Hanya penempatan aktif yang dapat diproses untuk kenaikan kelas.',
                ], 422);
            }

            $student = Student::whereKey($enrollment->student_id)
                ->lockForUpdate()
                ->first();
            if (!$student) {
                return response()->json([
                    'message' => 'Data murid tidak ditemukan.',
                ], 404);
            }

            $sourceClassroom = Classroom::with([
                'gradeLevel',
                'major',
                'academicYear',
            ])
                ->whereKey($enrollment->classroom_id)
                ->lockForUpdate()
                ->first();
            if (
                !$sourceClassroom ||
                !$sourceClassroom->gradeLevel ||
                !$sourceClassroom->major ||
                !$sourceClassroom->academicYear
            ) {
                return response()->json([
                    'message' => 'Data kelas asal belum lengkap.',
                ], 422);
            }

            $targetClassroom = Classroom::with([
                'gradeLevel',
                'major',
                'academicYear',
            ])
                ->whereKey($validated['classroom_id'])
                ->lockForUpdate()
                ->first();
            if (
                !$targetClassroom ||
                !$targetClassroom->gradeLevel ||
                !$targetClassroom->major ||
                !$targetClassroom->academicYear
            ) {
                return response()->json([
                    'message' => 'Data kelas tujuan atau informasi akademiknya tidak lengkap.',
                ], 422);
            }
            if (!$targetClassroom->status) {
                return response()->json([
                    'message' => 'Kelas tujuan sedang tidak aktif.',
                ], 422);
            }

            if ($sourceClassroom->gradeLevel->level_number >= 12) {
                return response()->json([
                    'message' => 'Murid tingkat 12 tidak dapat dinaikkan lagi. Gunakan proses kelulusan.',
                ], 422);
            }
            if ($sourceClassroom->major_id != $targetClassroom->major_id) {
                return response()->json([
                    'message' => 'Kenaikan kelas hanya diperbolehkan dalam jurusan yang sama.',
                ], 422);
            }

            $expectedLevel = $sourceClassroom->gradeLevel->level_number + 1;

            if ($targetClassroom->gradeLevel->level_number != $expectedLevel) {
                return response()->json([
                    'message' => "Kenaikan kelas harus menuju tingkat {$expectedLevel}. Murid tidak diperbolehkan melompati tingkat kelas.",
                ], 422);
            }

            $nextAcademicYear = AcademicYear::whereDate(
                    'start_date',
                    '>',
                    $sourceClassroom->academicYear->start_date
                )
                ->orderBy('start_date')
                ->first();
            if (!$nextAcademicYear) {
                return response()->json([
                    'message' => 'Tahun ajaran berikutnya belum tersedia.',
                ], 422);
            }

            if ($targetClassroom->academic_year_id != $nextAcademicYear->id) {
                return response()->json([
                    'message' => 'Kenaikan kelas hanya dapat dilakukan pada tahun ajaran berikutnya.',
                ], 422);
            }

            $hasPendingWithdrawal = $enrollment->withdrawalRequests()
                ->where('status', 'pending')
                ->exists();
            if ($hasPendingWithdrawal) {
                return response()->json([
                    'message' => 'Murid memiliki pengajuan pengunduran diri yang masih menunggu persetujuan.',
                ], 409);
            }

            $promotionDate = $validated['enrollment_date'];
            $targetAcademicYear = $targetClassroom->academicYear;
            if (
                $promotionDate < $targetAcademicYear->start_date->format('Y-m-d') ||
                $promotionDate > $targetAcademicYear->end_date->format('Y-m-d')
            ) {
                return response()->json([
                    'message' => 'Tanggal kenaikan kelas harus berada dalam rentang tahun ajaran tujuan.',
                ], 422);
            }

            $hasActiveEnrollment = StudentEnrollment::where(
                    'student_id',
                    $enrollment->student_id
                )
                ->where('status', 'active')
                ->whereHas('classroom', function ($query) use ($targetClassroom) {
                    $query->where(
                        'academic_year_id',
                        $targetClassroom->academic_year_id
                    );
                })
                ->exists();
            if ($hasActiveEnrollment) {
                return response()->json([
                    'message' => 'Murid sudah memiliki penempatan aktif pada tahun ajaran tujuan.',
                ], 409);
            }

            $enrollment->update([
                'status' => 'completed',
                'exit_date' => $promotionDate,
            ]);

            $newEnrollment = StudentEnrollment::create([
                'student_id' => $enrollment->student_id,
                'classroom_id' => $targetClassroom->id,
                'enrollment_date' => $promotionDate,
                'status' => 'active',
                'exit_date' => null,
                'notes' => $validated['notes'] ?? null,
            ]);
            $newEnrollment->load([
                'student.profile.role',
                'classroom.gradeLevel',
                'classroom.major',
                'classroom.academicYear',
            ]);
            return response()->json([
                'message' => 'Murid berhasil dinaikkan ke tingkat kelas berikutnya.',
                'previous_enrollment' => $enrollment,
                'new_enrollment' => $newEnrollment,
            ], 201);
        });
    }


    public function repeat(Request $request, $id)
    {
        $unauthorized = $this->authorizeRole($request, ['admin']);

        if ($unauthorized) {
            return $unauthorized;
        }

        $validated = $request->validate([
            'classroom_id' => ['required', 'exists:classrooms,id'],
            'enrollment_date' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
        ], [
            'classroom_id.required' => 'Kelas tujuan wajib dipilih.',
            'classroom_id.exists' => 'Kelas tujuan tidak ditemukan.',
            'enrollment_date.required' => 'Tanggal pengulangan kelas wajib diisi.',
            'enrollment_date.date' => 'Format tanggal pengulangan kelas tidak valid.',
            'notes.string' => 'Catatan harus berupa teks.',
        ]);

        return DB::transaction(function () use ($validated, $id) {
            $enrollment = StudentEnrollment::whereKey($id)
                ->lockForUpdate()
                ->first();
            if (!$enrollment) {
                return response()->json([
                    'message' => 'Data penempatan murid tidak ditemukan.',
                ], 404);
            }
            if ($enrollment->status !== 'active') {
                return response()->json([
                    'message' => 'Hanya penempatan aktif yang dapat diproses untuk pengulangan kelas.',
                ], 422);
            }

            $student = Student::whereKey($enrollment->student_id)
                ->lockForUpdate()
                ->first();
            if (!$student) {
                return response()->json([
                    'message' => 'Data murid tidak ditemukan.',
                ], 404);
            }

            $sourceClassroom = Classroom::with([
                'gradeLevel',
                'major',
                'academicYear',
            ])
                ->whereKey($enrollment->classroom_id)
                ->lockForUpdate()
                ->first();
            if (
                !$sourceClassroom ||
                !$sourceClassroom->gradeLevel ||
                !$sourceClassroom->major ||
                !$sourceClassroom->academicYear
            ) {
                return response()->json([
                    'message' => 'Data kelas asal belum lengkap.',
                ], 422);
            }

            $targetClassroom = Classroom::with([
                'gradeLevel',
                'major',
                'academicYear',
            ])
                ->whereKey($validated['classroom_id'])
                ->lockForUpdate()
                ->first();
            if (
                !$targetClassroom ||
                !$targetClassroom->gradeLevel ||
                !$targetClassroom->major ||
                !$targetClassroom->academicYear
            ) {
                return response()->json([
                    'message' => 'Data kelas tujuan atau informasi akademiknya tidak lengkap.',
                ], 422);
            }
            if (!$targetClassroom->status) {
                return response()->json([
                    'message' => 'Kelas tujuan sedang tidak aktif.',
                ], 422);
            }

            if ($sourceClassroom->major_id != $targetClassroom->major_id) {
                return response()->json([
                    'message' => 'Pengulangan kelas hanya diperbolehkan dalam jurusan yang sama.',
                ], 422);
            }
            if (
                $sourceClassroom->gradeLevel->level_number !=
                $targetClassroom->gradeLevel->level_number
            ) {
                return response()->json([
                    'message' => 'Pengulangan kelas hanya diperbolehkan pada tingkat kelas yang sama.',
                ], 422);
            }

            $nextAcademicYear = AcademicYear::whereDate(
                    'start_date',
                    '>',
                    $sourceClassroom->academicYear->start_date
                )
                ->orderBy('start_date')
                ->first();
            if (!$nextAcademicYear) {
                return response()->json([
                    'message' => 'Tahun ajaran berikutnya belum tersedia.',
                ], 422);
            }

            if ($targetClassroom->academic_year_id != $nextAcademicYear->id) {
                return response()->json([
                    'message' => 'Pengulangan kelas hanya dapat dilakukan pada tahun ajaran berikutnya.',
                ], 422);
            }

            $hasPendingWithdrawal = $enrollment->withdrawalRequests()
                ->where('status', 'pending')
                ->exists();
            if ($hasPendingWithdrawal) {
                return response()->json([
                    'message' => 'Murid memiliki pengajuan pengunduran diri yang masih menunggu persetujuan.',
                ], 409);
            }

            $repeatDate = $validated['enrollment_date'];
            $targetAcademicYear = $targetClassroom->academicYear;

            if (
                $repeatDate < $targetAcademicYear->start_date->format('Y-m-d') ||
                $repeatDate > $targetAcademicYear->end_date->format('Y-m-d')
            ) {
                return response()->json([
                    'message' => 'Tanggal pengulangan kelas harus berada dalam rentang tahun ajaran tujuan.',
                ], 422);
            }

            $hasActiveEnrollment = StudentEnrollment::where(
                    'student_id',
                    $enrollment->student_id
                )
                ->where('status', 'active')
                ->whereHas('classroom', function ($query) use ($targetClassroom) {
                    $query->where(
                        'academic_year_id',
                        $targetClassroom->academic_year_id
                    );
                })
                ->exists();
            if ($hasActiveEnrollment) {
                return response()->json([
                    'message' => 'Murid sudah memiliki penempatan aktif pada tahun ajaran tujuan.',
                ], 409);
            }

            $enrollment->update([
                'status' => 'completed',
                'exit_date' => $repeatDate,
            ]);

            $newEnrollment = StudentEnrollment::create([
                'student_id' => $enrollment->student_id,
                'classroom_id' => $targetClassroom->id,
                'enrollment_date' => $repeatDate,
                'status' => 'active',
                'exit_date' => null,
                'notes' => $validated['notes'] ?? null,
            ]);
            $newEnrollment->load([
                'student.profile.role',
                'classroom.gradeLevel',
                'classroom.major',
                'classroom.academicYear',
            ]);
            return response()->json([
                'message' => 'Murid berhasil mengulang tingkat kelas pada tahun ajaran berikutnya.',
                'previous_enrollment' => $enrollment,
                'new_enrollment' => $newEnrollment,
            ], 201);
        });
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }
}
