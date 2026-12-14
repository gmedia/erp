<?php

use App\Http\Controllers\Recruitment\JobApplicantController;
use App\Http\Controllers\Recruitment\JobOfferController;
use App\Http\Controllers\Recruitment\JobVacancyController;
use Illuminate\Support\Facades\Route;

// Recruitment HRM (T6D-PR1, #1391). Baca = `recruitment`; tulis = `recruitment.{entitas}.create|edit|delete`.
// Parameter route memakai `ulid` (Rule 10). Transisi dan konversi pelamar memakai `recruitment.applicant.edit`.

Route::middleware('permission:recruitment,true')->group(function () {
    Route::get('job-vacancies', [JobVacancyController::class, 'index']);
    Route::get('job-vacancies/{job_vacancy}', [JobVacancyController::class, 'show']);
    Route::post('job-vacancies', [JobVacancyController::class, 'store'])->middleware('permission:recruitment.vacancy.create,true');
    Route::put('job-vacancies/{job_vacancy}', [JobVacancyController::class, 'update'])->middleware('permission:recruitment.vacancy.edit,true');
    Route::post('job-vacancies/{job_vacancy}/transition', [JobVacancyController::class, 'transition'])->middleware('permission:recruitment.vacancy.edit,true');
    Route::delete('job-vacancies/{job_vacancy}', [JobVacancyController::class, 'destroy'])->middleware('permission:recruitment.vacancy.delete,true');

    Route::get('job-applicants', [JobApplicantController::class, 'index']);
    Route::get('job-applicants/{job_applicant}', [JobApplicantController::class, 'show']);
    Route::post('job-applicants', [JobApplicantController::class, 'store'])->middleware('permission:recruitment.applicant.create,true');
    Route::put('job-applicants/{job_applicant}', [JobApplicantController::class, 'update'])->middleware('permission:recruitment.applicant.edit,true');
    Route::delete('job-applicants/{job_applicant}', [JobApplicantController::class, 'destroy'])->middleware('permission:recruitment.applicant.delete,true');
    Route::post('job-applicants/{job_applicant}/transition', [JobApplicantController::class, 'transition'])->middleware('permission:recruitment.applicant.edit,true');
    Route::post('job-applicants/{job_applicant}/convert', [JobApplicantController::class, 'convert'])->middleware('permission:recruitment.applicant.edit,true');

    Route::get('job-offers', [JobOfferController::class, 'index']);
    Route::get('job-offers/{job_offer}', [JobOfferController::class, 'show']);
    Route::post('job-offers', [JobOfferController::class, 'store'])->middleware('permission:recruitment.offer.create,true');
    Route::put('job-offers/{job_offer}', [JobOfferController::class, 'update'])->middleware('permission:recruitment.offer.edit,true');
    Route::delete('job-offers/{job_offer}', [JobOfferController::class, 'destroy'])->middleware('permission:recruitment.offer.delete,true');
});
