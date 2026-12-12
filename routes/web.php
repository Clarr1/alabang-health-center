<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\PatientCardController;
use App\Http\Controllers\PatientMedicalRecordPdfController;
use App\Http\Controllers\PrescriptionController;
use App\Http\Controllers\ProfessionalInformationController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportExportController;
use App\Livewire\AdminDashboard;
use App\Livewire\AuditLogs;
use App\Livewire\ConsultationRecords;
use App\Livewire\DetectionSettings;
use App\Livewire\DoctorSchedule;
use App\Livewire\EditPatient;
use App\Livewire\FamilyRecord;
use App\Livewire\FamilyTable;
use App\Livewire\FollowUps;
use App\Livewire\MedicalRecordDetails;
use App\Livewire\MedicalRecordsForm;
use App\Livewire\MedicalRecordsTable;
use App\Livewire\PatientInformationForm;
use App\Livewire\PatientServiceQueue;
use App\Livewire\PatientTable;
use App\Livewire\PrenatalRecords;
use App\Livewire\QueueDisplay;
use App\Livewire\QueueManagement;
use App\Livewire\ReportsAnalytics;
use App\Livewire\SyndromeManagement;
use App\Livewire\SyndromicSurveillance;
use App\Livewire\UsersRoles;
use App\Livewire\VaccineRecords;
use App\Livewire\VitalSignRecords;
use App\Livewire\VitalSignsForm;
use Illuminate\Support\Facades\Route;

Route::get('/', [AuthenticatedSessionController::class, 'create'])->middleware('guest')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/prescriptions/{prescription}', [PrescriptionController::class, 'show'])->whereNumber('prescription')->middleware('can:medical-records-view')->name('prescriptions.show');
    Route::get('/prescriptions/{prescription}/pdf', [PrescriptionController::class, 'pdf'])->whereNumber('prescription')->middleware('can:medical-records-view')->name('prescriptions.pdf');
    Route::get('/reports', ReportsAnalytics::class)->middleware('can:reports-view')->name('reports.index');
    Route::get('/reports/print', [ReportExportController::class, 'print'])->middleware('can:reports-view')->name('reports.print');
    Route::get('/reports/pdf', [ReportExportController::class, 'download'])->middleware('can:reports-view')->name('reports.pdf');
    Route::get('/syndromic-surveillance', SyndromicSurveillance::class)->middleware('can:surveillance-view')->name('surveillance.index');
    Route::get('/syndromic-surveillance/alerts', SyndromicSurveillance::class)->middleware('can:surveillance-view')->name('surveillance.alerts');
    Route::get('/syndromic-surveillance/alerts/{alertId}/investigation', SyndromicSurveillance::class)->whereNumber('alertId')->middleware('can:surveillance-review')->name('surveillance.investigation');
    Route::get('/syndromic-surveillance/history', SyndromicSurveillance::class)->middleware('can:surveillance-view')->name('surveillance.history');
    Route::get('/syndromic-surveillance/settings', DetectionSettings::class)->middleware('can:surveillance-manage')->name('surveillance.settings');
    Route::get('/syndromic-surveillance/definitions', SyndromeManagement::class)->middleware('can:surveillance-approve')->name('surveillance.definitions');
    Route::get('/follow-ups', FollowUps::class)->middleware('can:follow-ups-manage')->name('follow-ups.index');
    Route::get('/doctor-schedule', DoctorSchedule::class)->middleware('can:doctor-schedule-view')->name('doctor-schedule.index');
    Route::get('/users-roles', UsersRoles::class)->middleware('can:manage-accounts')->name('users-roles.index');
    Route::get('/audit-logs', AuditLogs::class)->middleware('can:audit-log-view')->name('audit-logs.index');
    Route::get('/queues', QueueManagement::class)->middleware('can:queue-view')->name('queues.index');
    Route::get('/pre-natal', PatientServiceQueue::class)->defaults('service', 'Pre-Natal')->middleware('can:queue-consult')->name('pre-natal.index');
    Route::get('/pre-natal/records', PrenatalRecords::class)->middleware('can:queue-consult')->name('pre-natal.records');
    Route::get('/vaccine/records', VaccineRecords::class)->middleware('can:queue-consult')->name('vaccine.records');
    Route::get('/doctors-consultation/records', ConsultationRecords::class)->middleware('can:medical-records-view')->name('consultation.records');
    Route::get('/vaccine', PatientServiceQueue::class)->defaults('service', 'Vaccine')->middleware('can:queue-consult')->name('vaccine.index');
    Route::get('/queues/display', QueueDisplay::class)->middleware('can:queue-view')->name('queues.display');
    Route::get('/queues/{queue_id}/vital-signs/{patient_id}', VitalSignsForm::class)->middleware('can:queue-vitals')->name('queues.vital-signs');
    Route::get('/queues/{queue_id}/consultation/{patient_id}', MedicalRecordsForm::class)->middleware('can:queue-consult')->name('queues.consultation');
    Route::get('/patient-information-form', PatientInformationForm::class)->middleware('can:queue-register')->name('patient.information-form');
    Route::get('/patients', PatientTable::class)->middleware('can:patient-records-view')->name('patients.index');
    Route::get('/patients/families', FamilyTable::class)->middleware('can:queue-view')->name('families.index');
    Route::get('/patients/families/{household}', FamilyRecord::class)->middleware('can:queue-view')->name('families.show');
    Route::get('/patients/families/{familyHouseholdId}/members/{record}', MedicalRecordDetails::class)->whereNumber('familyHouseholdId')->middleware('can:medical-records-view')->name('families.members.show');
    Route::get('/patients/{patient}/edit', EditPatient::class)->middleware('can:queue-register')->name('patients.edit');
    Route::get('/patients/{patient}/card', [PatientCardController::class, 'show'])->middleware('can:patient-records-view')->name('patients.card.show');
    Route::get('/patients/{patient}/card/pdf', [PatientCardController::class, 'download'])->middleware('can:patient-records-view')->name('patients.card.download');
    Route::get('/vital-signs/records', VitalSignRecords::class)->middleware('can:queue-vitals')->name('vital-signs.records');
    Route::get('/patient-vital-signs/{patient_id?}', VitalSignsForm::class)->middleware('can:queue-vitals')->name('patient.vital-signs-form');
    Route::get('/medical-records/records/{patient}/visits/{record}/pdf', [PatientMedicalRecordPdfController::class, 'show'])->middleware('can:medical-records-view')->name('medical-records.pdf');
    Route::get('/medical-records/records/{patient}/visits/{record}/download', [PatientMedicalRecordPdfController::class, 'download'])->middleware('can:medical-records-view')->name('medical-records.download');
    Route::get('/medical-records/records/{patient}/visits/{record}/print', [PatientMedicalRecordPdfController::class, 'print'])->middleware('can:medical-records-view')->name('medical-records.print');
    Route::get('/medical-records/records/{record}/history', MedicalRecordDetails::class)->middleware('can:medical-records-view')->name('medical-records.history');
    Route::get('/medical-records/records/{record}', MedicalRecordDetails::class)->middleware('can:medical-records-view')->name('medical-records.show');
    Route::get('/medical-records/families', FamilyTable::class)->middleware('can:medical-records-view')->name('medical-records.families.index');
    Route::get('/medical-records/families/{household}', FamilyRecord::class)->middleware('can:medical-records-view')->name('medical-records.families.show');
    Route::get('/medical-records/families/{familyHouseholdId}/members/{record}', MedicalRecordDetails::class)->whereNumber('familyHouseholdId')->middleware('can:medical-records-view')->name('medical-records.families.members.show');
    Route::get('/medical-records/{patient_id?}', MedicalRecordsTable::class)->middleware('can:medical-records-view')->name('medical-records.index');
    Route::get('/doctors-consultation', MedicalRecordsForm::class)->middleware('can:queue-consult')->name('doctors-consultation.index');
    Route::redirect('/medical-form/{patient_id?}', '/doctors-consultation')->middleware('can:queue-consult')->name('medical-form.index');
});

Route::get('/admin/dashboard', AdminDashboard::class)->middleware(['auth', 'verified', 'can:manage-accounts'])->name('admin.dashboard');

Route::get('/dashboard', function () {
    return view('dashboard');
})->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::patch('/profile/professional-information', [ProfessionalInformationController::class, 'update'])->name('profile.professional-information.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
