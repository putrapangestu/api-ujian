<?php

use App\Http\Controllers\Api\ExamController;
use App\Models\Exam;
use App\Models\User;
use App\Models\UserExam;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('sends the remaining exam time computed from the server clock', function () {
    $this->freezeSecond();
    Illuminate\Support\Facades\Redis::shouldReceive('hgetall')->andReturn([]);
    $exam = Exam::create([
        'title' => 'Ujian Test',
        'duration' => 120,
        'start_date' => now()->subHours(3),
        'end_date' => now()->addHours(3),
    ]);
    $user = User::forceCreate(['name' => 'Siswa', 'email' => 'siswa@test.local', 'password' => 'x']);
    UserExam::create([
        'user_id' => $user->id,
        'exam_id' => $exam->id,
        'status' => UserExam::STATUS_IN_PROGRESS,
        'start_time' => now()->subMinutes(68),
    ]);

    $response = app(ExamController::class)->getExamQuestionsForStudent(request(), $exam->id, $user->id);

    expect($response->getData(true)['data']['time_remaining'])->toBe(52 * 60);
});
