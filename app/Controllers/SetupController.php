<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;

/** Departments, shifts and public holidays. */
final class SetupController
{
    public function departments(): void
    {
        Auth::requireRole('admin', 'hr');
        view('setup/departments', [
            'title' => __('Departments'),
            'departments' => DB::all(
                "SELECT d.*, COUNT(e.id) AS employees FROM departments d
                   LEFT JOIN employees e ON e.department_id = d.id AND e.status = 'active'
                  GROUP BY d.id ORDER BY d.name"
            ),
        ]);
    }

    public function saveDepartment(?string $id = null): void
    {
        Auth::requireRole('admin', 'hr');
        $name = mb_substr((string) input('name', ''), 0, 120);
        if ($name === '') {
            flash('error', __('Name is required.'));
            redirect('/departments');
        }
        try {
            $id ? DB::update('departments', ['name' => $name], 'id = ?', [(int) $id]) : DB::insert('departments', ['name' => $name]);
            flash('success', __('Department saved.'));
        } catch (\PDOException) {
            flash('error', __('A department with this name already exists.'));
        }
        redirect('/departments');
    }

    public function deleteDepartment(string $id): void
    {
        Auth::requireRole('admin', 'hr');
        DB::run('DELETE FROM departments WHERE id = ?', [(int) $id]);
        flash('success', __('Department deleted.'));
        redirect('/departments');
    }

    public function shifts(): void
    {
        Auth::requireRole('admin', 'hr');
        view('setup/shifts', [
            'title' => __('Shifts'),
            'shifts' => DB::all(
                'SELECT s.*, COUNT(e.id) AS employees FROM shifts s LEFT JOIN employees e ON e.shift_id = s.id
                  GROUP BY s.id ORDER BY s.name'
            ),
        ]);
    }

    public function saveShift(?string $id = null): void
    {
        Auth::requireRole('admin', 'hr');
        $name = mb_substr((string) input('name', ''), 0, 80);
        $start = (string) input('start_time', '');
        $end = (string) input('end_time', '');
        $grace = input_int('grace_minutes') ?? 0;
        $weekend = array_values(array_unique(array_filter(
            array_map('intval', (array) ($_POST['weekend_days'] ?? [])),
            static fn ($d) => $d >= 0 && $d <= 6
        )));
        sort($weekend);
        if ($name === '' || !preg_match('/^\d{2}:\d{2}$/', $start) || !preg_match('/^\d{2}:\d{2}$/', $end) || $start === $end || $grace < 0 || $grace > 240) {
            flash('error', __('Enter a name, valid start/end times and a grace period between 0 and 240 minutes.'));
            redirect('/shifts');
        }
        $data = [
            'name' => $name,
            'start_time' => $start . ':00',
            'end_time' => $end . ':00',
            'grace_minutes' => $grace,
            'weekend_days' => implode(',', $weekend),
        ];
        $id ? DB::update('shifts', $data, 'id = ?', [(int) $id]) : DB::insert('shifts', $data);
        flash('success', __('Shift saved.'));
        redirect('/shifts');
    }

    public function deleteShift(string $id): void
    {
        Auth::requireRole('admin', 'hr');
        DB::run('DELETE FROM shifts WHERE id = ?', [(int) $id]);
        flash('success', __('Shift deleted. Its employees now use the default shift.'));
        redirect('/shifts');
    }

    public function holidays(): void
    {
        Auth::requireRole('admin', 'hr');
        $year = (int) (input_int('year') ?? date('Y'));
        view('setup/holidays', [
            'title' => __('Public holidays'),
            'year' => $year,
            'holidays' => DB::all('SELECT * FROM holidays WHERE YEAR(holiday_date) = ? ORDER BY holiday_date', [$year]),
        ]);
    }

    public function saveHoliday(): void
    {
        Auth::requireRole('admin', 'hr');
        $from = (string) input('date', '');
        $to = (string) input('to_date', '') ?: $from;
        $name = mb_substr((string) input('name', ''), 0, 120);
        if (!valid_date($from) || !valid_date($to) || $to < $from || $name === '' || count(date_range($from, $to)) > 31) {
            flash('error', __('Enter a name and a valid date range (max 31 days).'));
            back('/holidays');
        }
        foreach (date_range($from, $to) as $d) {
            DB::run('INSERT INTO holidays (holiday_date, name) VALUES (?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name)', [$d, $name]);
        }
        flash('success', __('Holiday saved.'));
        redirect('/holidays', ['year' => substr($from, 0, 4)]);
    }

    public function deleteHoliday(string $id): void
    {
        Auth::requireRole('admin', 'hr');
        DB::run('DELETE FROM holidays WHERE id = ?', [(int) $id]);
        flash('success', __('Holiday deleted.'));
        back('/holidays');
    }
}
