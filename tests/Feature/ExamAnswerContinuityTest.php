<?php

use App\Http\Controllers\Api\ExamController;
use App\Models\Exam;
use App\Models\Question;
use App\Models\QuestionCategory;
use App\Models\QuestionExam;
use App\Models\QuestionGroup;
use App\Models\QuestionOption;
use App\Models\User;
use App\Models\UserAnswer;
use App\Models\UserExam;
use App\Services\ExamService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

// Ujian berjalan dengan satu soal TWK dan satu soal TIU
function makeOngoingExam(): array
{
    $exam = Exam::create(['title' => 'T', 'duration' => 120, 'start_date' => now()->subHour(), 'end_date' => now()->addHour()]);
    $user = User::forceCreate(['name' => 'S', 'email' => uniqid().'@test.local', 'password' => 'x']);
    $student = App\Models\Student::forceCreate(['user_id' => $user->id, 'name' => 'S', 'birth_date' => '2000-01-01', 'group_id' => App\Models\StudentGroup::forceCreate(['name' => uniqid()])->id, 'address' => 'x', 'phone' => '0', 'nisn' => uniqid()]);
    $userExam = UserExam::create(['user_id' => $user->id, 'student_id' => $student->id, 'exam_id' => $exam->id, 'status' => UserExam::STATUS_IN_PROGRESS, 'start_time' => now()->subMinutes(10)]);

    $questions = [];
    foreach (['TWK', 'TIU'] as $i => $code) {
        $category = QuestionCategory::forceCreate(['name' => $code, 'code' => $code]);
        $group = QuestionGroup::forceCreate(['name' => $code, 'code' => $code, 'question_category_id' => $category->id]);
        $question = Question::forceCreate(['exam_id' => $exam->id, 'question_group_id' => $group->id, 'question_text' => $code, 'question_type' => 'multiple_choice']);
        $option = QuestionOption::forceCreate(['question_id' => $question->id, 'option_text' => 'a', 'is_correct' => true, 'score' => 5]);
        QuestionExam::forceCreate(['exam_id' => $exam->id, 'question_id' => $question->id, 'question_group_id' => $group->id, 'question_number' => $i + 1, 'question_order' => $i + 1]);
        $questions[$code] = ['question' => $question, 'option' => $option];
    }

    return [$exam, $user, $userExam, $questions];
}

it('counts answers already saved on the server in the category scores', function () {
    [$exam, $user, $userExam, $q] = makeOngoingExam();
    UserAnswer::forceCreate(['user_exam_id' => $userExam->id, 'question_id' => $q['TWK']['question']->id, 'question_option_id' => $q['TWK']['option']->id, 'answer' => '', 'is_correct' => true, 'score' => 5]);

    // Browser hanya mengirim jawaban TIU
    $result = app(ExamService::class)->finishExam($exam->id, $user->id, [
        ['question_id' => $q['TIU']['question']->id, 'question_option_id' => $q['TIU']['option']->id],
    ]);

    expect($result['success'])->toBeTrue($result['message']);
    $summary = $result['data']['summary'];
    $scores = collect($summary['category_scores'])->pluck('score', 'category_code')->all();
    expect($scores)->toEqual(['TWK' => 5, 'TIU' => 5])
        ->and($summary['total_score'])->toBe(10)
        ->and((int) $userExam->refresh()->score)->toBe(10);
});

it('returns answers that are still only in redis to the exam page', function () {
    [$exam, $user, $userExam, $q] = makeOngoingExam();
    $questionId = $q['TWK']['question']->id;
    UserAnswer::forceCreate(['user_exam_id' => $userExam->id, 'question_id' => $questionId, 'answer' => '']);
    Redis::shouldReceive('hgetall')
        ->with("exam:{$exam->id}:answers:{$userExam->id}")
        ->andReturn([$questionId => json_encode(['question_option_id' => $q['TWK']['option']->id])]);

    $response = app(ExamController::class)->getExamQuestionsForStudent(request(), $exam->id, $user->id);

    expect($response->getData(true)['data']['questions'][0]['question_option_id'])->toBe($q['TWK']['option']->id);
});

it('keeps the score of list-style answers when force submitted again', function () {
    [$exam, $user, $userExam, $q] = makeOngoingExam();
    UserAnswer::forceCreate(['user_exam_id' => $userExam->id, 'question_id' => $q['TWK']['question']->id, 'answer' => json_encode([$q['TWK']['option']->id]), 'is_correct' => true, 'score' => 5]);
    Redis::shouldReceive('hgetall')->andReturn([]);
    $service = app(ExamService::class);

    $result = $service->finishExam($exam->id, $user->id, $service->collectAnswersForFinish($userExam));

    expect($result['data']['summary']['total_score'])->toBe(5);
});
