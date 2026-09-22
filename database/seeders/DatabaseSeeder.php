<?php

namespace Database\Seeders;

use App\Enums\SystemRole;
use App\Models\AcademicCycle;
use App\Models\AcademicLevel;
use App\Models\AcademicPeriod;
use App\Models\Attendance;
use App\Models\Course;
use App\Models\Grade;
use App\Models\Institution;
use App\Models\Role;
use App\Models\Section;
use App\Models\Shift;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\TeacherAssignment;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $roles = collect(SystemRole::cases())->mapWithKeys(fn (SystemRole $role) => [
            $role->value => Role::query()->firstOrCreate(
                ['name' => $role->value],
                ['description' => 'Rol base del sistema', 'is_active' => true],
            ),
        ]);

        User::query()->firstOrCreate(
            ['email' => 'superadmin@sistema.local'],
            [
                'name' => 'Superadmin',
                'password' => 'password',
                'status' => 'active',
                'role_id' => $roles[SystemRole::Superadmin->value]->id,
            ],
        );

        User::query()->firstOrCreate(
            ['email' => 'coordinador@sistema.local'],
            [
                'name' => 'Coordinador',
                'password' => 'password',
                'status' => 'active',
                'role_id' => $roles[SystemRole::Coordinador->value]->id,
            ],
        );

        $level = AcademicLevel::query()->firstOrCreate(['name' => 'Primaria'], ['description' => 'Nivel base']);
        $shift = Shift::query()->firstOrCreate(['name' => 'Matutina']);
        $grade = Grade::query()->firstOrCreate(['name' => 'Primero'], ['academic_level_id' => $level->id]);
        $section = Section::query()->firstOrCreate(['name' => 'A'], ['grade_id' => $grade->id, 'shift_id' => $shift->id, 'capacity' => 30]);
        $teacher = Teacher::query()->firstOrCreate(['code' => 'DOC-001'], ['first_name' => 'Ana', 'last_name' => 'López', 'status' => 'active']);
        $course = Course::query()->firstOrCreate(['code' => 'MAT-01'], ['name' => 'Matemática', 'status' => 'active']);
        $period = AcademicPeriod::query()->firstOrCreate(['name' => 'Bimestre 1', 'year' => now()->year], ['status' => 'active']);

        TeacherAssignment::query()->firstOrCreate([
            'teacher_id' => $teacher->id,
            'course_id' => $course->id,
            'grade_id' => $grade->id,
            'section_id' => $section->id,
            'academic_period_id' => $period->id,
        ]);

        $student = Student::query()->firstOrCreate(
            ['code' => 'EST-001'],
            [
                'first_name' => 'Carlos',
                'last_name' => 'Pérez',
                'grade_id' => $grade->id,
                'section_id' => $section->id,
                'status' => 'active',
            ],
        );

        Attendance::query()->firstOrCreate([
            'student_id' => $student->id,
            'date' => now()->toDateString(),
        ], [
            'time' => now()->format('H:i:s'),
            'status' => 'Presente',
            'method' => 'Manual',
        ]);

        Institution::query()->firstOrCreate([
            'name' => 'Sistema Escolar',
        ], [
            'institution_name' => 'Institución Demo',
            'email' => 'info@institucion.local',
            'phone' => '5555-5555',
            'address' => 'Ciudad de Guatemala',
            'current_academic_year' => (string) now()->year,
            'is_active' => true,
        ]);

        AcademicCycle::query()->firstOrCreate([
            'name' => 'Ciclo actual',
            'year' => now()->year,
        ], [
            'is_active' => true,
        ]);
    }
}
