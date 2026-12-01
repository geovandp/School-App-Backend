<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $teacherUserMap = $this->resolveTeacherToUserMap();

        // Validasi dulu sebelum mengubah FK agar tidak gagal di tengah jalan.
        $assignmentCreators = DB::table('assignments')->distinct()->pluck('created_by');
        foreach ($assignmentCreators as $teacherId) {
            if (!isset($teacherUserMap[$teacherId])) {
                throw new RuntimeException("Tidak dapat memetakan assignments.created_by (teacher_id={$teacherId}) ke users.id.");
            }
        }

        $reviewers = DB::table('submission_reviews')->distinct()->pluck('reviewed_by');
        foreach ($reviewers as $teacherId) {
            if (!isset($teacherUserMap[$teacherId])) {
                throw new RuntimeException("Tidak dapat memetakan submission_reviews.reviewed_by (teacher_id={$teacherId}) ke users.id.");
            }
        }

        Schema::table('assignments', function (Blueprint $table) {
            $table->dropForeign(['created_by']);
        });

        Schema::table('submission_reviews', function (Blueprint $table) {
            $table->dropForeign(['reviewed_by']);
        });

        DB::transaction(function () use ($teacherUserMap) {
            foreach (DB::table('assignments')->select('id', 'created_by')->get() as $row) {
                DB::table('assignments')
                    ->where('id', $row->id)
                    ->update(['created_by' => $teacherUserMap[$row->created_by]]);
            }

            foreach (DB::table('submission_reviews')->select('id', 'reviewed_by')->get() as $row) {
                DB::table('submission_reviews')
                    ->where('id', $row->id)
                    ->update(['reviewed_by' => $teacherUserMap[$row->reviewed_by]]);
            }
        });

        Schema::table('assignments', function (Blueprint $table) {
            $table->foreign('created_by')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
        });

        Schema::table('submission_reviews', function (Blueprint $table) {
            $table->foreign('reviewed_by')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $userTeacherMap = $this->resolveUserToTeacherMap();

        Schema::table('assignments', function (Blueprint $table) {
            $table->dropForeign(['created_by']);
        });

        Schema::table('submission_reviews', function (Blueprint $table) {
            $table->dropForeign(['reviewed_by']);
        });

        DB::transaction(function () use ($userTeacherMap) {
            foreach (DB::table('assignments')->select('id', 'created_by')->get() as $row) {
                if (isset($userTeacherMap[$row->created_by])) {
                    DB::table('assignments')
                        ->where('id', $row->id)
                        ->update(['created_by' => $userTeacherMap[$row->created_by]]);
                }
            }

            foreach (DB::table('submission_reviews')->select('id', 'reviewed_by')->get() as $row) {
                if (isset($userTeacherMap[$row->reviewed_by])) {
                    DB::table('submission_reviews')
                        ->where('id', $row->id)
                        ->update(['reviewed_by' => $userTeacherMap[$row->reviewed_by]]);
                }
            }
        });

        Schema::table('assignments', function (Blueprint $table) {
            $table->foreign('created_by')
                ->references('id')
                ->on('teachers')
                ->restrictOnDelete();
        });

        Schema::table('submission_reviews', function (Blueprint $table) {
            $table->foreign('reviewed_by')
                ->references('id')
                ->on('teachers')
                ->restrictOnDelete();
        });
    }

    private function resolveTeacherToUserMap(): array
    {
        $map = [];
        $teachers = DB::table('teachers')->get();

        foreach ($teachers as $teacher) {
            $userId = $teacher->user_id;

            if (is_null($userId) && !is_null($teacher->employee_id)) {
                $emp = DB::table('employees')->where('id', $teacher->employee_id)->first();
                if ($emp) {
                    $userId = $emp->user_id;
                    if (is_null($userId) && !is_null($emp->profile_id)) {
                        $userId = DB::table('users')->where('profile_id', $emp->profile_id)->value('id')
                            ?? DB::table('user_profiles')->where('id', $emp->profile_id)->value('user_id');
                    }
                }
            }

            if (is_null($userId) && !is_null($teacher->profile_id)) {
                $userId = DB::table('users')->where('profile_id', $teacher->profile_id)->value('id')
                    ?? DB::table('user_profiles')->where('id', $teacher->profile_id)->value('user_id');
            }

            if (!is_null($userId)) {
                $map[$teacher->id] = $userId;
            }
        }

        return $map;
    }

    private function resolveUserToTeacherMap(): array
    {
        $map = [];
        foreach ($this->resolveTeacherToUserMap() as $teacherId => $userId) {
            $map[$userId] = $teacherId;
        }

        return $map;
    }
};
