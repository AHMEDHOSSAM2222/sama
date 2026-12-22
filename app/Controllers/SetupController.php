<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Services\LoginRole;

/** Departments, shifts and public holidays. */
final class SetupController
{
    public function departments(): void
    {
        Auth::requirePermission('organization');
        view('setup/departments', [
            'title' => __('Departments'),
            'departments' => DB::all(
                "SELECT d.*, COUNT(e.id) AS employees, CONCAT(m.first_name, ' ', m.last_name) AS manager_name,
                        CONCAT(t.first_name, ' ', t.last_name) AS team_leader_name
                   FROM departments d
                   LEFT JOIN employees e ON e.department_id = d.id AND e.status = 'active'
                   LEFT JOIN employees m ON m.id = d.manager_id
                   LEFT JOIN employees t ON t.id = d.team_leader_id
                  GROUP BY d.id ORDER BY d.name"
            ),
            'employees' => DB::all("SELECT id, code, first_name, last_name FROM employees WHERE status = 'active' ORDER BY first_name"),
        ]);
    }

    public function saveDepartment(?string $id = null): void
    {
        Auth::requirePermission('organization');
        $name = mb_substr((string) input('name', ''), 0, 120);
        if ($name === '') {
            flash('error', __('Name is required.'));
            redirect('/departments');
        }
        $manager = input_int('manager_id');
        $leader = input_int('team_leader_id');
        $exists = static fn (?int $id) => $id && DB::val('SELECT id FROM employees WHERE id = ?', [$id]) ? $id : null;
        $data = ['name' => $name, 'manager_id' => $exists($manager), 'team_leader_id' => $exists($leader)];
        if (Auth::isAdmin()) { // the role and pages its staff's logins get: only the admin gives pages
            $role = (string) input('login_role', '');
            $chosen = array_map('strval', (array) ($_POST['permissions'] ?? []));
            $data['login_role'] = in_array($role, LoginRole::ROLES, true) ? $role : null;
            $data['login_permissions'] = $data['login_role'] ? implode(',', array_intersect(array_keys(Auth::PERMISSIONS), $chosen)) : null;
        }
        try {
            if ($id) {
                DB::update('departments', $data, 'id = ?', [(int) $id]);
            } else {
                $id = DB::insert('departments', $data);
            }
            flash('success', __('Department saved.'));
        } catch (\PDOException) {
            flash('error', __('A department with this name already exists.'));
            redirect('/departments');
        }
        if (Auth::isAdmin() && !empty($data['login_role']) && input('apply_logins')) {
            $n = LoginRole::applyToDepartment((int) $id);
            if ($n) {
                flash('info', __(':n login(s) of this department now open: :pages', [':n' => $n, ':pages' => LoginRole::label(LoginRole::ofDepartment((int) $id))]));
            }
        }
        redirect('/departments');
    }

    public function deleteDepartment(string $id): void
    {
        Auth::requirePermission('organization');
        DB::run('DELETE FROM departments WHERE id = ?', [(int) $id]);
        flash('success', __('Department deleted.'));
        redirect('/departments');
    }

    public function companies(): void
    {
        Auth::requirePermission('organization');
        view('setup/companies', [
            'title' => __('Clients'),
            'companies' => DB::all(
                "SELECT c.id, c.name, c.kind,
                        (SELECT COUNT(*) FROM branches b WHERE b.company_id = c.id) AS branches,
                        (SELECT COUNT(*) FROM teams t WHERE t.company_id = c.id) AS teams,
                        (SELECT COUNT(*) FROM employees e WHERE e.company_id = c.id AND e.status = 'active') AS employees
                   FROM companies c ORDER BY c.name"
            ),
            'ownStaff' => (int) DB::val("SELECT COUNT(*) FROM employees WHERE status = 'active' AND company_id IS NULL"),
        ]);
    }

    public function saveCompany(?string $id = null): void
    {
        Auth::requirePermission('organization');
        $name = trim(mb_substr((string) input('name', ''), 0, 120));
        if ($name === '') {
            flash('error', __('Name is required.'));
            redirect('/companies');
        }
        $data = ['name' => $name, 'kind' => input('kind') === 'bank' ? 'bank' : 'company']; // just the name and the type
        if (DB::val('SELECT id FROM companies WHERE name = ? AND id <> ?', [$name, (int) $id])) {
            flash('error', __('A client with this name already exists.'));
            redirect('/companies');
        }
        $id ? DB::update('companies', $data, 'id = ?', [(int) $id]) : DB::insert('companies', $data);
        flash('success', __('Saved.'));
        redirect('/companies');
    }

    public function deleteCompany(string $id): void
    {
        Auth::requirePermission('organization');
        $active = (int) DB::val("SELECT COUNT(*) FROM employees WHERE company_id = ? AND status = 'active'", [(int) $id]);
        if ($active > 0) {
            flash('error', __('This client still has :n active employees. Move them to another client first.', [':n' => $active]));
            redirect('/companies');
        }
        DB::run('DELETE FROM companies WHERE id = ?', [(int) $id]); // its branches go too; former employees keep their record
        flash('success', __('Deleted.'));
        redirect('/companies');
    }

    public function branches(): void
    {
        Auth::requirePermission('organization');
        $company = input_int('company_id');
        view('setup/branches', [
            'title' => __('Branches'),
            'branches' => DB::all(
                "SELECT b.id, b.name, b.company_id, c.name AS company,
                        (SELECT COUNT(*) FROM employees e WHERE e.branch_id = b.id AND e.status = 'active') AS employees,
                        (SELECT COUNT(*) FROM employees e WHERE e.branch_id = b.id AND e.status = 'inactive') AS inactive,
                        (SELECT COUNT(*) FROM devices d WHERE d.branch_id = b.id) AS devices,
                        (SELECT COUNT(DISTINCT e.team_id) FROM employees e WHERE e.branch_id = b.id AND e.status = 'active' AND e.team_id IS NOT NULL) AS teams
                   FROM branches b LEFT JOIN companies c ON c.id = b.company_id"
                . ($company ? ' WHERE b.company_id = ' . $company : '') . '
                  ORDER BY c.name IS NOT NULL, c.name, b.name'
            ),
            'companies' => company_list(),
            'company' => $company,
            'companyName' => $company ? DB::val('SELECT name FROM companies WHERE id = ?', [$company]) : null,
            'unassigned' => (int) DB::val("SELECT COUNT(*) FROM employees WHERE status = 'active' AND branch_id IS NULL"),
        ]);
    }

    public function saveBranch(?string $id = null): void
    {
        Auth::requirePermission('organization');
        $name = trim(mb_substr((string) input('name', ''), 0, 120));
        $company = input_int('company_id');
        $company = $company && DB::val('SELECT id FROM companies WHERE id = ?', [$company]) ? $company : null;
        $back = '/branches' . ($company ? '?company_id=' . $company : '');
        if ($name === '') {
            flash('error', __('Name is required.'));
            redirect($back);
        }
        if (DB::val('SELECT id FROM branches WHERE name = ? AND company_id <=> ? AND id <> ?', [$name, $company, (int) $id])) {
            flash('error', __('A branch with this name already exists.'));
            redirect($back);
        }
        $data = ['company_id' => $company, 'name' => $name]; // a branch is just its name (under a bank when added from its filter)
        DB::tx(static function () use ($id, $data): void {
            if (!$id) {
                DB::insert('branches', $data);
                return;
            }
            DB::update('branches', $data, 'id = ?', [(int) $id]);
            if ($data['company_id']) { // the branch's employees work for its company
                DB::run('UPDATE employees SET company_id = ? WHERE branch_id = ?', [$data['company_id'], (int) $id]);
            }
        });
        flash('success', __('Branch saved.'));
        redirect($back);
    }

    public function deleteBranch(string $id): void
    {
        Auth::requirePermission('organization');
        DB::run('DELETE FROM branches WHERE id = ?', [(int) $id]); // employees and terminals stay, without a branch
        flash('success', __('Branch deleted.'));
        back('/branches');
    }

    /** Teams inside a bank or company (e.g. CIB "Active"), each with its own team leader and head of collection. */
    public function teams(): void
    {
        Auth::requirePermission('organization');
        $company = input('company_id') === 'none' ? 'none' : input_int('company_id');
        view('setup/teams', [
            'title' => __('Teams'),
            'teams' => DB::all( // each team, then the teams inside it; a team's count includes the teams inside it
                "SELECT t.*, c.name AS company, c.kind, p.name AS parent, p.schedule AS parent_schedule, CONCAT(l.first_name, ' ', l.last_name) AS leader_name,
                        CONCAT(pl.first_name, ' ', pl.last_name) AS parent_leader_name,
                        CONCAT(h.first_name, ' ', h.last_name) AS head_name, CONCAT(ph.first_name, ' ', ph.last_name) AS parent_head_name,
                        (SELECT COUNT(*) FROM teams s WHERE s.parent_id = t.id) AS inside,
                        (SELECT COUNT(*) FROM employees e WHERE (e.team_id = t.id OR e.team_id IN (SELECT id FROM teams s WHERE s.parent_id = t.id)) AND e.status = 'active') AS employees
                   FROM teams t LEFT JOIN companies c ON c.id = t.company_id LEFT JOIN employees l ON l.id = t.team_leader_id
                   LEFT JOIN teams p ON p.id = t.parent_id LEFT JOIN employees pl ON pl.id = p.team_leader_id
                   LEFT JOIN employees h ON h.id = t.head_id LEFT JOIN employees ph ON ph.id = p.head_id"
                . match (true) { $company === 'none' => ' WHERE t.company_id IS NULL', (bool) $company => ' WHERE t.company_id = ' . (int) $company, default => '' }
                . ' ORDER BY c.name IS NULL, c.name, COALESCE(p.name, t.name), t.parent_id IS NOT NULL, t.name'
            ),
            'parents' => array_values(array_filter(team_list(), static fn ($t) => $t['parent_id'] === null)), // teams that can hold others
            'companies' => company_list(),
            'company' => $company,
            'employees' => DB::all("SELECT id, code, first_name, last_name FROM employees WHERE status = 'active' ORDER BY first_name"),
        ]);
    }

    public function saveTeam(?string $id = null): void
    {
        Auth::requirePermission('organization');
        $name = trim(mb_substr((string) input('name', ''), 0, 120));
        $company = input_int('company_id');
        $company = $company && DB::val('SELECT id FROM companies WHERE id = ?', [$company]) ? $company : null;
        $parentId = input_int('parent_id');
        $parent = $parentId ? DB::one('SELECT id, company_id, parent_id FROM teams WHERE id = ?', [$parentId]) : null;
        if ($parent) {
            $company = $parent['company_id'] !== null ? (int) $parent['company_id'] : null; // a team inside a team works for the same company
        }
        $back = '/teams' . ($company ? '?company_id=' . $company : '');
        if ($name === '') {
            flash('error', __('Name is required.'));
            redirect($back);
        }
        if ($parent) {
            $error = match (true) {
                (int) $parent['id'] === (int) $id => __('A team cannot be inside itself.'),
                $parent['parent_id'] !== null => __('That team is already inside another team; a team inside a team cannot hold more teams.'),
                $id && (bool) DB::val('SELECT COUNT(*) FROM teams WHERE parent_id = ?', [(int) $id]) => __('This team has teams inside it, so it cannot go inside another team.'),
                default => null,
            };
            if ($error) {
                flash('error', $error);
                redirect($back);
            }
        }
        if (DB::val('SELECT id FROM teams WHERE name = ? AND company_id <=> ? AND id <> ?', [$name, $company, (int) $id])) {
            flash('error', __('This client already has a team with this name.'));
            redirect($back);
        }
        $employee = static fn (?int $id) => $id && DB::val('SELECT id FROM employees WHERE id = ?', [$id]) ? $id : null;
        $data = [
            'company_id' => $company,
            'parent_id' => $parent ? (int) $parent['id'] : null,
            'name' => $name,
            'team_leader_id' => $employee(input_int('team_leader_id')),
            'head_id' => $employee(input_int('head_id')),
        ];
        DB::tx(static function () use ($id, $data): void {
            if (!$id) {
                DB::insert('teams', $data);
                return;
            }
            DB::update('teams', $data, 'id = ?', [(int) $id]);
            DB::run('UPDATE teams SET company_id = ? WHERE parent_id = ?', [$data['company_id'], (int) $id]); // the teams inside move with it
            DB::run('UPDATE employees SET company_id = ? WHERE team_id = ? OR team_id IN (SELECT id FROM teams WHERE parent_id = ?)', [$data['company_id'], (int) $id, (int) $id]); // a team's people work for its company
        });
        flash('success', __('Team saved.'));
        redirect($back);
    }

    public function deleteTeam(string $id): void
    {
        Auth::requirePermission('organization');
        DB::run('DELETE FROM teams WHERE id = ?', [(int) $id]); // its employees stay, without a team; the teams inside it stand on their own
        flash('success', __('Team deleted.'));
        back('/teams');
    }

    public function shifts(): void
    {
        Auth::requirePermission('organization');
        view('setup/shifts', [
            'title' => __('Shifts'),
            'shifts' => self::shiftRows(),
        ]);
    }

    /** The shifts with how many employees are on each, for the Shifts page and Settings. */
    public static function shiftRows(): array
    {
        return DB::all(
            'SELECT s.*, COUNT(e.id) AS employees FROM shifts s LEFT JOIN employees e ON e.shift_id = s.id
              GROUP BY s.id ORDER BY s.name'
        );
    }

    /** The shift forms are on the Shifts page and in Settings → Attendance and pay rules: back to where the user was. */
    private static function shiftsPage(): string
    {
        return input('back') === 'rules' && Auth::can('settings') ? '/settings/rules' : '/shifts';
    }

    public function saveShift(?string $id = null): void
    {
        Auth::requirePermission('organization');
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
            redirect(self::shiftsPage());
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
        redirect(self::shiftsPage());
    }

    public function deleteShift(string $id): void
    {
        Auth::requirePermission('organization');
        DB::run('DELETE FROM shifts WHERE id = ?', [(int) $id]);
        flash('success', __('Shift deleted. Its employees now use the default shift.'));
        redirect(self::shiftsPage());
    }

    public function holidays(): void
    {
        Auth::requirePermission('organization');
        $year = (int) (input_int('year') ?? date('Y'));
        view('setup/holidays', [
            'title' => __('Public holidays'),
            'year' => $year,
            'holidays' => DB::all(
                "SELECT h.*,
                        (SELECT GROUP_CONCAT(hd.department_id) FROM holiday_departments hd WHERE hd.holiday_id = h.id) AS working_ids,
                        (SELECT GROUP_CONCAT(d.name ORDER BY d.name SEPARATOR ', ') FROM holiday_departments hd JOIN departments d ON d.id = hd.department_id WHERE hd.holiday_id = h.id) AS working_names,
                        (SELECT GROUP_CONCAT(ht.team_id) FROM holiday_teams ht WHERE ht.holiday_id = h.id) AS working_team_ids
                   FROM holidays h WHERE YEAR(h.holiday_date) = ? ORDER BY h.holiday_date",
                [$year]
            ),
            'departments' => DB::all('SELECT id, name FROM departments ORDER BY name'),
            'teams' => team_list(),
        ]);
    }

    public function saveHoliday(): void
    {
        Auth::requirePermission('organization');
        $from = (string) input('date', '');
        $to = (string) input('to_date', '') ?: $from;
        $name = mb_substr((string) input('name', ''), 0, 120);
        if (!valid_date($from) || !valid_date($to) || $to < $from || $name === '' || count(date_range($from, $to)) > 31) {
            flash('error', __('Enter a name and a valid date range (max 31 days).'));
            back('/holidays');
        }
        $working = $this->workingDepartments();
        $teams = $this->workingTeams();
        DB::tx(function () use ($from, $to, $name, $working, $teams): void {
            foreach (date_range($from, $to) as $d) {
                DB::run('INSERT INTO holidays (holiday_date, name) VALUES (?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name)', [$d, $name]);
                $this->setWorking((int) DB::val('SELECT id FROM holidays WHERE holiday_date = ?', [$d]), $working, $teams);
            }
        });
        flash('success', __('Holiday saved.'));
        redirect('/holidays', ['year' => substr($from, 0, 4)]);
    }

    /** Edit a holiday's name and the departments and teams that work normally on it. */
    public function updateHoliday(string $id): void
    {
        Auth::requirePermission('organization');
        $holiday = DB::one('SELECT * FROM holidays WHERE id = ?', [(int) $id]);
        $name = mb_substr((string) input('name', ''), 0, 120);
        if (!$holiday || $name === '') {
            flash('error', __('Name is required.'));
            back('/holidays');
        }
        DB::update('holidays', ['name' => $name], 'id = ?', [$holiday['id']]);
        $this->setWorking((int) $holiday['id'], $this->workingDepartments(), $this->workingTeams());
        flash('success', __('Holiday saved.'));
        redirect('/holidays', ['year' => substr($holiday['holiday_date'], 0, 4)]);
    }

    /** @return list<int> */
    private function workingDepartments(): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['working_departments'] ?? [])))));
        if (!$ids) {
            return [];
        }
        return array_map('intval', array_column(DB::all('SELECT id FROM departments WHERE id IN (' . DB::in($ids) . ')', $ids), 'id'));
    }

    /** @return list<int> */
    private function workingTeams(): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['working_teams'] ?? [])))));
        if (!$ids) {
            return [];
        }
        return array_map('intval', array_column(DB::all('SELECT id FROM teams WHERE id IN (' . DB::in($ids) . ')', $ids), 'id'));
    }

    private function setWorking(int $holidayId, array $departmentIds, array $teamIds): void
    {
        DB::run('DELETE FROM holiday_departments WHERE holiday_id = ?', [$holidayId]);
        foreach ($departmentIds as $dept) {
            DB::insert('holiday_departments', ['holiday_id' => $holidayId, 'department_id' => $dept]);
        }
        DB::run('DELETE FROM holiday_teams WHERE holiday_id = ?', [$holidayId]);
        foreach ($teamIds as $team) {
            DB::insert('holiday_teams', ['holiday_id' => $holidayId, 'team_id' => $team]);
        }
    }

    public function deleteHoliday(string $id): void
    {
        Auth::requirePermission('organization');
        DB::run('DELETE FROM holidays WHERE id = ?', [(int) $id]);
        flash('success', __('Holiday deleted.'));
        back('/holidays');
    }
}
