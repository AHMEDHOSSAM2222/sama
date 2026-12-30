<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Services\ReportFile;
use App\Services\Reports;

/** All reports in one place: a list by topic, and each one on the screen with its filters, as Excel and as PDF. */
final class ReportController
{
    public function index(): void
    {
        $user = Auth::requireLogin();
        $reports = Reports::forUser($user);
        if (!$reports) {
            abort(403, __('You have no reports.'));
        }
        $topics = [];
        foreach (Reports::topics() as $topic => [$label, $icon]) {
            $list = array_filter($reports, static fn ($r) => $r['topic'] === $topic);
            if ($list) {
                $topics[$topic] = ['label' => $label, 'icon' => $icon, 'reports' => $list];
            }
        }
        view('reports/index', ['title' => __('Reports'), 'topics' => $topics]);
    }

    public function show(string $key): void
    {
        $user = Auth::requireLogin();
        $report = Reports::find($key, $user);
        if (!$report) {
            abort(404, __('Report not found.'));
        }
        $f = Reports::filters($report);
        if (!empty($f['employee_id']) && $report['only'] && !in_array($f['employee_id'], $report['only'], true)) {
            abort(403, __('This employee is not in your team.'));
        }
        $built = Reports::build($report, $f);
        if (($format = export_format()) !== null) {
            ReportFile::send($built, $format);
        }
        $sheet = $built['sheets'][0];
        $total = count($sheet['rows']);
        [$sheet['rows'], $pager] = paginate($sheet['rows']);
        $has = static fn (string $filter): bool => in_array($filter, $report['filters'], true);
        $people = $has('people');
        view('reports/show', [
            'title' => $report['title'],
            'report' => $report,
            'f' => $f,
            'query' => array_filter(array_diff_key($f, ['cut' => 1] + (isset($f['month']) ? ['from' => 1, 'to' => 1] : [])), static fn ($v) => $v !== null && $v !== ''),
            'info' => $built['info'],
            'sheet' => $sheet,
            'columns' => ReportFile::visible($built['sheets'][0]),
            'total' => $total,
            'pager' => $pager,
            'statuses' => Reports::statuses($report),
            // a team leader's people are few: the employee is enough to choose from
            'departments' => $people && !$report['only'] ? DB::all('SELECT id, name FROM departments ORDER BY name') : [],
            'companies' => $people && !$report['only'] ? company_list() : [],
            'branches' => $people && !$report['only'] ? branch_list() : [],
            'teams' => ($people && !$report['only']) || $has('team') ? team_list() : [],
            'employees' => $people ? DB::all('SELECT id, code, first_name, last_name, status FROM employees'
                . ($report['only'] ? ' WHERE id IN (' . DB::in($report['only']) . ')' : '') . " ORDER BY status = 'inactive', first_name, last_name", $report['only'] ?? []) : [],
        ]);
    }
}
