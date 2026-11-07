<?php

namespace App\Http\Controllers;

use App\Enums\OnsaExam;
use App\Http\Requests\ImportCsvRequest;
use App\Models\AuditLog;
use App\Models\OnsaExaminee;
use App\Support\Onsa\OnsaImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Online Notice of School Assignment: the examinees of each examination, and
 * the CSV import that fills them.
 */
class OnsaController extends Controller
{
    public function index(Request $request): Response
    {
        $exam = OnsaExam::tryFrom((string) $request->query('exam'));
        $search = trim((string) $request->query('search', ''));

        $examinees = $exam === null ? null : OnsaExaminee::query()
            ->where('exam', $exam)
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('examinee_no', 'like', '%'.$search.'%')
                ->orWhere('lname', 'like', '%'.$search.'%')
                ->orWhere('fname', 'like', '%'.$search.'%')
                ->orWhere('school', 'like', '%'.$search.'%')))
            ->orderByRaw('CAST(examinee_no AS UNSIGNED), examinee_no')
            ->paginate(50)
            ->withQueryString()
            ->through(fn (OnsaExaminee $examinee) => [
                'id' => $examinee->id,
                'examinee_no' => str_pad($examinee->examinee_no, 6, '0', STR_PAD_LEFT),
                'lname' => $examinee->lname,
                'fname' => $examinee->fname,
                'ext_name' => $examinee->ext_name,
                'mname' => $examinee->mname,
                'minitial' => $examinee->minitial,
                'school' => $examinee->school,
                'room_no' => $examinee->room_no === null ? null : str_pad($examinee->room_no, 3, '0', STR_PAD_LEFT),
                'birth_date' => $examinee->birth_date,
                'birth_place' => $examinee->birth_place,
                'pwd_status' => $examinee->pwd_status,
            ]);

        // Personal data: record who opened an examination's list (not each search or page).
        if ($exam !== null && ! $request->hasAny(['page', 'search'])) {
            AuditLog::record('onsa.examinees.viewed', after: ['exam' => $exam->value]);
        }

        return Inertia::render('Onsa/Index', [
            'exams' => $this->exams(),
            'exam' => $exam?->value,
            'search' => $search,
            'examinees' => $examinees,
        ]);
    }

    public function importPage(): Response
    {
        return Inertia::render('Onsa/Import', [
            'exams' => $this->exams(),
            'counts' => OnsaExaminee::query()->selectRaw('exam, COUNT(*) as total')->groupBy('exam')->pluck('total', 'exam'),
        ]);
    }

    public function import(ImportCsvRequest $request, string $exam, OnsaImporter $importer): RedirectResponse
    {
        $exam = OnsaExam::tryFrom($exam) ?? abort(404);
        $result = $importer->import($exam, $request->file('csv_file'));

        AuditLog::record('onsa.examinees.imported', after: ['exam' => $exam->value, 'file' => $request->file('csv_file')->getClientOriginalName(), ...$result->toArray(), 'errors' => count($result->errors)]);

        return back()
            ->with('status', "Import complete. {$result->imported} record(s) processed.")
            ->with('import', $result->toArray());
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function exams(): array
    {
        return array_map(fn (OnsaExam $exam) => ['value' => $exam->value, 'label' => $exam->label()], OnsaExam::cases());
    }
}
