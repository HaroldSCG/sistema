# Project Tree

``text
sistema/
├── app/
│   ├── Enums/
│   │   └── SystemRole.php
│   ├── Filament/
│   │   ├── Pages/
│   │   │   ├── AcademicReport.php
│   │   │   ├── AdministrativeReport.php
│   │   │   ├── AttendanceHistory.php
│   │   │   ├── AttendanceManual.php
│   │   │   ├── AttendanceQr.php
│   │   │   ├── AttendanceReport.php
│   │   │   ├── BasePage.php
│   │   │   ├── BaseReportPage.php
│   │   │   ├── Dashboard.php
│   │   │   ├── DisciplinaryReport.php
│   │   │   ├── InstitutionalReport.php
│   │   │   ├── StudentFollowUp.php
│   │   │   └── SystemConfiguration.php
│   │   ├── Resources/
│   │   │   ├── AcademicCycleResource/
│   │   │   │   └── Pages/
│   │   │   │       ├── CreateAcademicCycle.php
│   │   │   │       ├── EditAcademicCycle.php
│   │   │   │       └── ListAcademicCycles.php
│   │   │   ├── AcademicLevelResource/
│   │   │   │   └── Pages/
│   │   │   │       ├── CreateAcademicLevel.php
│   │   │   │       ├── EditAcademicLevel.php
│   │   │   │       └── ListAcademicLevels.php
│   │   │   ├── AcademicPeriodResource/
│   │   │   │   └── Pages/
│   │   │   │       ├── CreateAcademicPeriod.php
│   │   │   │       ├── EditAcademicPeriod.php
│   │   │   │       └── ListAcademicPeriods.php
│   │   │   ├── AttendanceJustificationResource/
│   │   │   │   └── Pages/
│   │   │   │       ├── CreateAttendanceJustification.php
│   │   │   │       ├── EditAttendanceJustification.php
│   │   │   │       └── ListAttendanceJustifications.php
│   │   │   ├── AttendanceResource/
│   │   │   │   └── Pages/
│   │   │   │       ├── CreateAttendance.php
│   │   │   │       ├── EditAttendance.php
│   │   │   │       └── ListAttendances.php
│   │   │   ├── CourseResource/
│   │   │   │   └── Pages/
│   │   │   │       ├── CreateCourse.php
│   │   │   │       ├── EditCourse.php
│   │   │   │       └── ListCourses.php
│   │   │   ├── GradeResource/
│   │   │   │   └── Pages/
│   │   │   │       ├── CreateGrade.php
│   │   │   │       ├── EditGrade.php
│   │   │   │       └── ListGrades.php
│   │   │   ├── IncidentResource/
│   │   │   │   └── Pages/
│   │   │   │       ├── CreateIncident.php
│   │   │   │       ├── EditIncident.php
│   │   │   │       └── ListIncidents.php
│   │   │   ├── InstitutionResource/
│   │   │   │   └── Pages/
│   │   │   │       ├── CreateInstitution.php
│   │   │   │       ├── EditInstitution.php
│   │   │   │       └── ListInstitutions.php
│   │   │   ├── LogbookResource/
│   │   │   │   └── Pages/
│   │   │   │       ├── CreateLogbook.php
│   │   │   │       ├── EditLogbook.php
│   │   │   │       └── ListLogbooks.php
│   │   │   ├── ObservationResource/
│   │   │   │   └── Pages/
│   │   │   │       ├── CreateObservation.php
│   │   │   │       ├── EditObservation.php
│   │   │   │       └── ListObservations.php
│   │   │   ├── PermissionResource/
│   │   │   │   └── Pages/
│   │   │   │       ├── CreatePermission.php
│   │   │   │       ├── EditPermission.php
│   │   │   │       └── ListPermissions.php
│   │   │   ├── RoleResource/
│   │   │   │   └── Pages/
│   │   │   │       ├── CreateRole.php
│   │   │   │       ├── EditRole.php
│   │   │   │       └── ListRoles.php
│   │   │   ├── SectionResource/
│   │   │   │   └── Pages/
│   │   │   │       ├── CreateSection.php
│   │   │   │       ├── EditSection.php
│   │   │   │       └── ListSections.php
│   │   │   ├── ShiftResource/
│   │   │   │   └── Pages/
│   │   │   │       ├── CreateShift.php
│   │   │   │       ├── EditShift.php
│   │   │   │       └── ListShifts.php
│   │   │   ├── StudentResource/
│   │   │   │   └── Pages/
│   │   │   │       ├── CreateStudent.php
│   │   │   │       ├── EditStudent.php
│   │   │   │       └── ListStudents.php
│   │   │   ├── SystemParameterResource/
│   │   │   │   └── Pages/
│   │   │   │       ├── CreateSystemParameter.php
│   │   │   │       ├── EditSystemParameter.php
│   │   │   │       └── ListSystemParameters.php
│   │   │   ├── TeacherAssignmentResource/
│   │   │   │   └── Pages/
│   │   │   │       ├── CreateTeacherAssignment.php
│   │   │   │       ├── EditTeacherAssignment.php
│   │   │   │       └── ListTeacherAssignments.php
│   │   │   ├── TeacherResource/
│   │   │   │   └── Pages/
│   │   │   │       ├── CreateTeacher.php
│   │   │   │       ├── EditTeacher.php
│   │   │   │       └── ListTeachers.php
│   │   │   ├── UserResource/
│   │   │   │   └── Pages/
│   │   │   │       ├── CreateUser.php
│   │   │   │       ├── EditUser.php
│   │   │   │       └── ListUsers.php
│   │   │   ├── AcademicCycleResource.php
│   │   │   ├── AcademicLevelResource.php
│   │   │   ├── AcademicPeriodResource.php
│   │   │   ├── AttendanceJustificationResource.php
│   │   │   ├── AttendanceResource.php
│   │   │   ├── BaseResource.php
│   │   │   ├── CourseResource.php
│   │   │   ├── GradeResource.php
│   │   │   ├── IncidentResource.php
│   │   │   ├── InstitutionResource.php
│   │   │   ├── LogbookResource.php
│   │   │   ├── ObservationResource.php
│   │   │   ├── PermissionResource.php
│   │   │   ├── RoleResource.php
│   │   │   ├── SectionResource.php
│   │   │   ├── ShiftResource.php
│   │   │   ├── StudentResource.php
│   │   │   ├── SystemParameterResource.php
│   │   │   ├── TeacherAssignmentResource.php
│   │   │   ├── TeacherResource.php
│   │   │   └── UserResource.php
│   │   └── Widgets/
│   │       ├── AttendanceChart.php
│   │       ├── AttendanceStats.php
│   │       ├── CourseStats.php
│   │       ├── IncidentStats.php
│   │       ├── RecentIncidents.php
│   │       ├── RecentStudentObservations.php
│   │       ├── StudentStats.php
│   │       └── TeacherStats.php
│   ├── Http/
│   │   └── Controllers/
│   │       └── Controller.php
│   ├── Models/
│   │   ├── AcademicCycle.php
│   │   ├── AcademicLevel.php
│   │   ├── AcademicPeriod.php
│   │   ├── Attendance.php
│   │   ├── AttendanceJustification.php
│   │   ├── Course.php
│   │   ├── Grade.php
│   │   ├── Incident.php
│   │   ├── Institution.php
│   │   ├── Logbook.php
│   │   ├── Observation.php
│   │   ├── Permission.php
│   │   ├── Role.php
│   │   ├── Section.php
│   │   ├── Shift.php
│   │   ├── Student.php
│   │   ├── SystemParameter.php
│   │   ├── Teacher.php
│   │   ├── TeacherAssignment.php
│   │   └── User.php
│   ├── Providers/
│   │   ├── Filament/
│   │   │   └── AdminPanelProvider.php
│   │   └── AppServiceProvider.php
│   └── Support/
│       └── Filament/
│           └── RoleGate.php
├── bootstrap/
│   ├── cache/
│   │   ├── .gitignore
│   │   ├── packages.php
│   │   └── services.php
│   ├── app.php
│   └── providers.php
├── config/
│   ├── app.php
│   ├── auth.php
│   ├── cache.php
│   ├── database.php
│   ├── filesystems.php
│   ├── logging.php
│   ├── mail.php
│   ├── queue.php
│   ├── services.php
│   └── session.php
├── database/
│   ├── factories/
│   │   └── UserFactory.php
│   ├── migrations/
│   │   ├── 0001_01_01_000000_create_users_table.php
│   │   ├── 0001_01_01_000001_create_cache_table.php
│   │   ├── 0001_01_01_000002_create_jobs_table.php
│   │   ├── 2026_09_22_000100_add_admin_fields_to_users_table.php
│   │   └── 2026_09_22_000200_create_admin_skeleton_tables.php
│   ├── seeders/
│   │   └── DatabaseSeeder.php
│   ├── .gitignore
│   └── database.sqlite
├── public/
│   ├── css/
│   │   └── filament/
│   │       └── filament/
│   │           └── app.css
│   ├── fonts/
│   │   └── filament/
│   │       └── filament/
│   │           └── inter/
│   │               ├── index.css
│   │               ├── inter-cyrillic-ext-wght-normal-IYF56FF6.woff2
│   │               ├── inter-cyrillic-wght-normal-JEOLYBOO.woff2
│   │               ├── inter-greek-ext-wght-normal-EOVOK2B5.woff2
│   │               ├── inter-greek-wght-normal-IRE366VL.woff2
│   │               ├── inter-latin-ext-wght-normal-HA22NDSG.woff2
│   │               ├── inter-latin-wght-normal-NRMW37G5.woff2
│   │               └── inter-vietnamese-wght-normal-CE5GGD3W.woff2
│   ├── js/
│   │   └── filament/
│   │       ├── actions/
│   │       │   └── actions.js
│   │       ├── filament/
│   │       │   ├── app.js
│   │       │   └── echo.js
│   │       ├── forms/
│   │       │   └── components/
│   │       │       ├── checkbox-list.js
│   │       │       ├── code-editor.js
│   │       │       ├── color-picker.js
│   │       │       ├── date-time-picker.js
│   │       │       ├── file-upload.js
│   │       │       ├── key-value.js
│   │       │       ├── markdown-editor.js
│   │       │       ├── rich-editor.js
│   │       │       ├── select.js
│   │       │       ├── slider.js
│   │       │       ├── tags-input.js
│   │       │       └── textarea.js
│   │       ├── notifications/
│   │       │   └── notifications.js
│   │       ├── schemas/
│   │       │   ├── components/
│   │       │   │   ├── actions.js
│   │       │   │   ├── tabs.js
│   │       │   │   └── wizard.js
│   │       │   └── schemas.js
│   │       ├── support/
│   │       │   └── support.js
│   │       ├── tables/
│   │       │   ├── components/
│   │       │   │   └── columns/
│   │       │   │       ├── checkbox.js
│   │       │   │       ├── select.js
│   │       │   │       ├── text-input.js
│   │       │   │       └── toggle.js
│   │       │   └── tables.js
│   │       └── widgets/
│   │           └── components/
│   │               ├── stats-overview/
│   │               │   └── stat/
│   │               │       └── chart.js
│   │               └── chart.js
│   ├── .htaccess
│   ├── favicon.ico
│   ├── fonts-manifest.dev.json
│   ├── hot
│   ├── index.php
│   └── robots.txt
├── resources/
│   ├── css/
│   │   └── app.css
│   ├── js/
│   │   └── app.js
│   └── views/
│       ├── filament/
│       │   └── pages/
│       │       ├── attendance-history.blade.php
│       │       ├── attendance-manual.blade.php
│       │       ├── attendance-qr.blade.php
│       │       ├── report-page.blade.php
│       │       ├── student-follow-up.blade.php
│       │       └── system-configuration.blade.php
│       ├── alt.blade.php
│       └── welcome.blade.php
├── routes/
│   ├── console.php
│   └── web.php
├── tests/
│   ├── Feature/
│   │   └── ExampleTest.php
│   ├── Unit/
│   │   └── ExampleTest.php
│   └── TestCase.php
├── .editorconfig
├── .env
├── .env.example
├── .gitattributes
├── .gitignore
├── .npmrc
├── artisan
├── composer.json
├── generate_tree.ps1
├── package-lock.json
├── package.json
├── phpunit.xml
├── README.md
└── vite.config.js
```
