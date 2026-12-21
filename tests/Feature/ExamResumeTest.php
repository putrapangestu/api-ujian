<?php

use App\Models\Exam;
use App\Models\User;
use App\Models\UserExam;
use App\Services\ExamService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

function makeUserExam(array $exam = [], array $userExam = []): UserExam
{
    $exam = Exam::create(array_merge([
        'title' => 'Ujian Test',
        'duration' => 90,
        'start_date' => now()->subHours(2),
        'end_date' => now()->addHours(2),
    ], $exam));

    $user = User::forceCreate([
        'name' => 'Siswa',
        'email' => uniqid().'@test.local',
        'password' => 'x',
    ]);

    return UserExam::create(array_merge([
        'user_id' => $user->id,
        'exam_id' => $exam->id,
        'status' => UserExam::STATUS_COMPLETED,
        'start_time' => now()->subMinutes(30),
        'end_time' => now()->subMinutes(10),
    ], $userExam));
}

it('collects answers that only exist in redis', function () {
    $ue = makeUserExam();
    Redis::shouldReceive('hgetall')
        ->with("exam:{$ue->exam_id}:answers:{$ue->id}")
        ->andReturn(['q-1' => json_encode(['question_option_id' => 'opt-1', 'time_spent' => 5])]);

    $items = app(ExamService::class)->collectAnswersForFinish($ue);

    expect($items)->toHaveCount(1)
        ->and($items[0])->toMatchArray([
            'question_id' => 'q-1',
            'question_option_id' => 'opt-1',
            'time_spent' => 5,
        ]);
});

it('resumes a completed exam and shifts start_time by the paused duration', function () {
    $ue = makeUserExam();
    $remainingBefore = 90 * 60 - $ue->start_time->diffInSeconds($ue->end_time);

    $result = app(ExamService::class)->resumeExam($ue->id);

    $ue->refresh();
    $remainingAfter = 90 * 60 - $ue->start_time->diffInSeconds(now());
    expect($result['success'])->toBeTrue()
        ->and($ue->status)->toBe(UserExam::STATUS_IN_PROGRESS)
        ->and($ue->end_time)->toBeNull()
        ->and(abs($remainingAfter - $remainingBefore))->toBeLessThan(3);
});

it('rejects resume after exam end_date', function () {
    $ue = makeUserExam(['end_date' => now()->subMinute()]);
    $startBefore = $ue->start_time->timestamp;

    $result = app(ExamService::class)->resumeExam($ue->id);

    $ue->refresh();
    expect($result['success'])->toBeFalse()
        ->and($ue->status)->toBe(UserExam::STATUS_COMPLETED)
        ->and($ue->start_time->timestamp)->toBe($startBefore);
});

it('rejects resume when status is not completed', function () {
    foreach ([UserExam::STATUS_PENDING, UserExam::STATUS_IN_PROGRESS] as $status) {
        $ue = makeUserExam([], ['status' => $status, 'end_time' => null]);
        $startBefore = $ue->start_time->timestamp;

        $result = app(ExamService::class)->resumeExam($ue->id);

        expect($result['success'])->toBeFalse()
            ->and($ue->refresh()->start_time->timestamp)->toBe($startBefore);
    }
});

it('rejects a second resume', function () {
    $ue = makeUserExam();
    $service = app(ExamService::class);
    $service->resumeExam($ue->id);
    $startAfterFirst = $ue->refresh()->start_time->timestamp;

    $second = $service->resumeExam($ue->id);

    expect($second['success'])->toBeFalse()
        ->and($ue->refresh()->start_time->timestamp)->toBe($startAfterFirst);
});

it('rejects resume when remaining time is zero', function () {
    $ue = makeUserExam([], [
        'start_time' => now()->subMinutes(100),
        'end_time' => now()->subMinutes(5),
    ]);

    $result = app(ExamService::class)->resumeExam($ue->id);

    expect($result['success'])->toBeFalse()
        ->and($ue->refresh()->status)->toBe(UserExam::STATUS_COMPLETED);
});
