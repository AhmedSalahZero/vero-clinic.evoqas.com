<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The activity record. One clinic sees only its own lines; the platform
 * owner sees every clinic's lines plus platform-level ones (new clinics,
 * plan changes).
 */
class AuditLogController extends Controller
{
    // ── Clinic ──────────────────────────────────────────────────

    public function index(Request $request): Response
    {
        $companyId = auth()->user()->company_id;

        return Inertia::render('Audit/Index', [
            'logs'     => $this->query($request, $companyId)->paginate(25)->withQueryString()->through(fn ($l) => $this->row($l)),
            'filters'  => $this->filters($request),
            'events'   => AuditLog::EVENTS,
            'people'   => User::query()->where('company_id', $companyId)->orderBy('name')->get(['id', 'name']),
            'companies' => null,
            'platform' => false,
            'export'   => route('auditlog.export', $request->query()),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        return $this->csv($this->query($request, auth()->user()->company_id), 'audit-log', false);
    }

    // ── Platform owner ──────────────────────────────────────────

    public function platform(Request $request): Response
    {
        return Inertia::render('Audit/Index', [
            'logs'     => $this->query($request, null)->with('company:id,name,name_ar')->paginate(25)->withQueryString()
                ->through(fn ($l) => $this->row($l) + ['company' => $l->company ? ['name' => $l->company->name, 'name_ar' => $l->company->name_ar] : null]),
            'filters'  => $this->filters($request),
            'events'   => AuditLog::EVENTS,
            'people'   => [],
            'companies' => Company::query()->orderBy('name')->get(['id', 'name', 'name_ar']),
            'platform' => true,
            'export'   => route('platform.activity.export', $request->query()),
        ]);
    }

    public function platformExport(Request $request): StreamedResponse
    {
        return $this->csv($this->query($request, null)->with('company:id,name'), 'platform-activity', true);
    }

    // ── shared ──────────────────────────────────────────────────

    /** @param int|null $companyId  null = all clinics (platform owner only — callers guard this) */
    private function query(Request $request, ?int $companyId): Builder
    {
        $f = $this->filters($request);

        return AuditLog::query()->with('user:id,name')
            ->when($companyId !== null, fn ($b) => $b->where('company_id', $companyId))
            ->when($companyId === null && $f['company'] !== '', fn ($b) => $b->where('company_id', (int) $f['company']))
            ->when(in_array($f['event'], AuditLog::EVENTS, true), fn ($b) => $b->where('event', $f['event']))
            ->when($f['user'] !== '', fn ($b) => $b->where('user_id', (int) $f['user']))
            ->when($this->isDate($f['from']), fn ($b) => $b->where('created_at', '>=', $f['from'].' 00:00:00'))
            ->when($this->isDate($f['to']), fn ($b) => $b->where('created_at', '<=', $f['to'].' 23:59:59'))
            ->orderByDesc('created_at')->orderByDesc('id');
    }

    private function filters(Request $request): array
    {
        return [
            'event'   => (string) $request->query('event', ''),
            'user'    => (string) $request->query('user', ''),
            'company' => (string) $request->query('company', ''),
            'from'    => (string) $request->query('from', ''),
            'to'      => (string) $request->query('to', ''),
        ];
    }

    private function isDate(string $v): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $v);
    }

    private function row(AuditLog $l): array
    {
        return [
            'id'          => $l->id,
            'event'       => $l->event,
            'description' => $l->description,
            'user'        => $l->user?->name,
            'subject'     => $l->subject_type,
            'ip'          => $l->ip,
            'at'          => $l->created_at?->format('Y-m-d H:i'),
        ];
    }

    private function csv(Builder $query, string $name, bool $withClinic): StreamedResponse
    {
        return response()->streamDownload(function () use ($query, $withClinic) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");   // so Excel reads Arabic correctly
            fputcsv($out, array_merge(['Date', 'Event', 'Description', 'User', 'IP'], $withClinic ? ['Clinic'] : []));

            $query->limit(5000)->get()->each(function (AuditLog $l) use ($out, $withClinic) {
                fputcsv($out, \App\Support\CsvSafe::row(array_merge(
                    [$l->created_at?->format('Y-m-d H:i'), $l->event, $l->description, $l->user?->name, $l->ip],
                    $withClinic ? [$l->company?->name] : []
                )));
            });

            fclose($out);
        }, $name.'-'.now()->format('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
