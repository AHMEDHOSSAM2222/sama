<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\DB;

/**
 * Imports employees and attendance punches from Excel / CSV sheets.
 * Column titles are matched by name (English or Arabic), in any order; extra columns are ignored.
 */
final class Importer
{
    public const EMPLOYEE_COLUMNS = [
        'code'        => ['code', 'employee code', 'emp code', 'employee id', 'emp id', 'id', 'staff id', 'كود', 'الكود', 'كود الموظف', 'رقم الموظف', 'الرقم الوظيفي'],
        'name'        => ['name', 'full name', 'employee name', 'employee', 'الاسم', 'اسم الموظف', 'الاسم بالكامل', 'الاسم الكامل', 'الموظف'],
        'first_name'  => ['first name', 'firstname', 'الاسم الأول'],
        'last_name'   => ['last name', 'lastname', 'surname', 'family name', 'اسم العائلة', 'اللقب'],
        'email'       => ['email', 'e-mail', 'mail', 'البريد', 'البريد الإلكتروني', 'الإيميل'],
        'phone'       => ['phone', 'mobile', 'telephone', 'tel', 'phone number', 'الهاتف', 'الموبايل', 'رقم الهاتف', 'التليفون', 'المحمول', 'رقم الموبايل'],
        'national_id' => ['national id', 'nid', 'id number', 'national number', 'الرقم القومي', 'رقم البطاقة'],
        'birth_date'  => ['birth date', 'date of birth', 'birthdate', 'birthday', 'dob', 'تاريخ الميلاد', 'تاريخ ميلاد', 'الميلاد'],
        'reference_number' => ['reference number', 'reference no', 'reference', 'ref no', 'ref number', 'ref', 'الرقم المرجعي', 'رقم مرجعي', 'الرقم المرجعى'],
        'address'     => ['address', 'home address', 'العنوان', 'عنوان', 'عنوان السكن', 'السكن'],
        'job_title'   => ['job title', 'title', 'position', 'job', 'الوظيفة', 'المسمى الوظيفي'],
        'department'  => ['department', 'dept', 'القسم', 'الإدارة'],
        'company'     => ['company', 'company / bank', 'company name', 'bank', 'client', 'clients', 'client name', 'الشركة', 'البنك', 'الشركة / البنك', 'العميل', 'العملاء', 'جهة العمل'],
        'team'        => ['team', 'team name', 'portfolio', 'التيم', 'تيم', 'الفريق', 'اسم التيم', 'المحفظة'],
        'branch'      => ['branch', 'branch name', 'location', 'site', 'office', 'الفرع', 'فرع', 'اسم الفرع', 'المكتب'],
        'shift'       => ['shift', 'الوردية', 'الشيفت'],
        'hire_date'   => ['hire date', 'hiring date', 'joining date', 'join date', 'start date', 'date of joining', 'تاريخ التعيين', 'تاريخ الالتحاق'],
        'base_salary' => ['base salary', 'salary', 'basic salary', 'basic', 'الراتب', 'الراتب الأساسي', 'المرتب', 'المرتب الأساسي', 'الأساسي'],
        'allowances'  => ['allowances', 'allowance', 'البدلات', 'بدلات'],
        'device_pin'  => ['device pin', 'pin', 'fingerprint id', 'user id', 'machine id', 'ac-no', 'ac no', 'رقم البصمة', 'كود البصمة', 'رقم الجهاز'],
        'card_number' => ['card', 'card number', 'card no', 'رقم الكارت', 'الكارت'],
        'team_leader' => ['team leader', 'team leader code', 'manager code', 'direct manager', 'التيم ليدر', 'كود التيم ليدر', 'قائد الفريق', 'المدير المباشر', 'كود المدير المباشر'],
        'status'      => ['status', 'الحالة'],
    ];

    public const ATTENDANCE_COLUMNS = [
        'code'       => ['code', 'employee code', 'emp code', 'employee id', 'emp id', 'id', 'staff id', 'كود', 'الكود', 'كود الموظف', 'رقم الموظف'],
        'device_pin' => ['device pin', 'pin', 'fingerprint id', 'user id', 'machine id', 'ac-no', 'ac no', 'enroll id', 'رقم البصمة', 'كود البصمة'],
        'datetime'   => ['datetime', 'date time', 'date/time', 'timestamp', 'time stamp', 'punch time', 'clock time', 'check time', 'التاريخ والوقت', 'وقت البصمة'],
        'date'       => ['date', 'day', 'التاريخ', 'اليوم'],
        'time'       => ['time', 'الوقت', 'الساعة'],
        'check_in'   => ['check in', 'in', 'time in', 'clock in', 'in time', 'حضور', 'الحضور', 'وقت الحضور', 'دخول'],
        'check_out'  => ['check out', 'out', 'time out', 'clock out', 'out time', 'انصراف', 'الانصراف', 'وقت الانصراف', 'خروج'],
    ];

    /**
     * @param list<list<string>> $rows
     * @return array{created:int,updated:int,skipped:int,errors:list<array{row:int,message:string}>}
     */
    public static function employees(array $rows): array
    {
        $result = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => []];
        [$headerRow, $map] = self::header($rows, self::EMPLOYEE_COLUMNS);
        if ($headerRow === null || !isset($map['code']) || (!isset($map['name']) && !isset($map['first_name']))) {
            $result['errors'][] = ['row' => 1, 'message' => __('Could not find the column titles. The sheet needs at least "Code" and "Name" columns.')];
            return $result;
        }
        // Names are matched loosely (norm(): case, spaces, Arabic letter forms), so "CIB" or "cib " in the sheet finds the
        // bank saved as "cib" instead of adding a second one.
        // A new company is a bank when its name says so (CIB, QNB, "… Bank", "بنك …"); HR can change it on the Companies page.
        $departments = [];
        foreach (DB::all('SELECT id, name FROM departments') as $d) {
            $departments[self::norm($d['name'])] ??= (int) $d['id'];
        }
        $companies = [];
        foreach (DB::all('SELECT id, name FROM companies ORDER BY id') as $c) {
            $companies[self::norm($c['name'])] ??= (int) $c['id'];
        }
        $branches = [];   // "companyId|norm(name)" => branch id (0 = our own offices)
        $branchNames = []; // norm(name) => list of [branch id, company id|null]
        foreach (DB::all('SELECT id, name, company_id FROM branches ORDER BY id') as $b) {
            $key = (int) $b['company_id'] . '|' . self::norm($b['name']);
            if (!isset($branches[$key])) {
                $branches[$key] = (int) $b['id'];
                $branchNames[self::norm($b['name'])][] = [(int) $b['id'], $b['company_id'] ? (int) $b['company_id'] : null];
            }
        }
        $teams = [];     // "companyId|norm(name)" => team id (0 = our own team)
        $teamNames = []; // norm(name) => list of [team id, company id|null]
        foreach (DB::all('SELECT id, name, company_id FROM teams ORDER BY id') as $t) {
            $key = (int) $t['company_id'] . '|' . self::norm($t['name']);
            if (!isset($teams[$key])) {
                $teams[$key] = (int) $t['id'];
                $teamNames[self::norm($t['name'])][] = [(int) $t['id'], $t['company_id'] ? (int) $t['company_id'] : null];
            }
        }
        $shifts = [];
        foreach (DB::all('SELECT id, name FROM shifts') as $s) {
            $shifts[self::norm($s['name'])] = (int) $s['id'];
        }
        $leaders = [];
        $touched = [];
        $usedPins = null;   // numbers in use, loaded when the first new employee needs one

        foreach ($rows as $i => $row) {
            if ($i <= $headerRow || !array_filter($row, static fn ($v) => trim((string) $v) !== '')) {
                continue;
            }
            $line = $i + 1;
            $get = static fn (string $key) => isset($map[$key]) ? self::clean((string) ($row[$map[$key]] ?? '')) : '';
            try {
                $code = $get('code');
                if ($code === '') {
                    $result['errors'][] = ['row' => $line, 'message' => __('Employee code is required.')];
                    $result['skipped']++;
                    continue;
                }
                $data = [];
                if (isset($map['first_name']) && $get('first_name') !== '') {
                    $data['first_name'] = mb_substr($get('first_name'), 0, 80);
                    $data['last_name'] = mb_substr($get('last_name'), 0, 80);
                } elseif ($get('name') !== '') {
                    [$first, $last] = self::splitName($get('name'));
                    $data['first_name'] = mb_substr($first, 0, 80);
                    $data['last_name'] = mb_substr($last, 0, 80);
                }
                foreach (['email', 'phone', 'national_id', 'reference_number', 'address', 'job_title', 'card_number'] as $f) {
                    if ($get($f) !== '') {
                        $data[$f] = mb_substr($get($f), 0, ['email' => 160, 'job_title' => 120, 'reference_number' => 60, 'address' => 255][$f] ?? 40);
                    }
                }
                if ($get('department') !== '') {
                    $dept = mb_substr($get('department'), 0, 120);
                    $departments[self::norm($dept)] ??= self::findOrInsert('departments', ['name' => $dept], ['is_collection' => (int) Collection::isName($dept)]);
                    $data['department_id'] = $departments[self::norm($dept)];
                }
                $companyId = null;
                if ($get('company') !== '') { // a new company / bank name creates it, like departments
                    $company = mb_substr($get('company'), 0, 120);
                    $companies[self::norm($company)] ??= self::findOrInsert('companies', ['name' => $company], ['kind' => self::looksLikeBank($company) ? 'bank' : 'company']);
                    $companyId = (int) $companies[self::norm($company)];
                    $data['company_id'] = $companyId;
                }
                if ($get('team') !== '') { // a team belongs to the row's company (or the employee's current one); a new name creates it
                    $team = mb_substr($get('team'), 0, 120);
                    $teamCompany = $companyId ?? (($c = DB::val('SELECT company_id FROM employees WHERE code = ?', [$code])) ? (int) $c : null);
                    $known = $teamNames[self::norm($team)] ?? [];
                    if ($teamCompany === null && count($known) === 1) { // the only team with that name decides the company
                        [$data['team_id'], $owner] = $known[0];
                        if ($owner) {
                            $data['company_id'] = $companyId = $owner;
                        }
                    } elseif ($teamCompany === null && count($known) > 1) {
                        $result['errors'][] = ['row' => $line, 'message' => __('Team ":t" exists at more than one client — add a "Client" column.', [':t' => $team])];
                    } else {
                        $key = ($teamCompany ?? 0) . '|' . self::norm($team);
                        if (!isset($teams[$key])) {
                            $teams[$key] = self::findOrInsert('teams', ['company_id' => $teamCompany, 'name' => $team]);
                            $teamNames[self::norm($team)][] = [$teams[$key], $teamCompany];
                        }
                        $data['team_id'] = $teams[$key];
                    }
                }
                if ($get('branch') !== '') { // a new branch name creates the branch (under the row's company)
                    $branch = mb_substr($get('branch'), 0, 120);
                    $bn = self::norm($branch);
                    $known = $branchNames[$bn] ?? [];
                    $officeOnly = isset($branches['0|' . $bn]) && ($companyId === null || !isset($branches[$companyId . '|' . $bn]));
                    if ($officeOnly) { // our own office by that name: staff of any company can work there
                        $known = [[$branches['0|' . $bn], null]];
                        $companyId = null;
                    }
                    if ($companyId === null && count($known) === 1) { // the only branch with that name decides the company
                        [$data['branch_id'], $owner] = $known[0];
                        if ($owner) {
                            $data['company_id'] = $owner;
                        }
                    } elseif ($companyId === null && count($known) > 1) {
                        $result['errors'][] = ['row' => $line, 'message' => __('Branch ":b" exists at more than one client — add a "Client" column.', [':b' => $branch])];
                    } else {
                        $key = ($companyId ?? 0) . '|' . $bn;
                        if (!isset($branches[$key])) {
                            $branches[$key] = self::findOrInsert('branches', ['company_id' => $companyId, 'name' => $branch]);
                            $branchNames[$bn][] = [$branches[$key], $companyId];
                        }
                        $data['branch_id'] = $branches[$key];
                    }
                }
                if ($get('shift') !== '') {
                    if (!isset($shifts[self::norm($get('shift'))])) {
                        $result['errors'][] = ['row' => $line, 'message' => __('Shift ":s" not found — default shift used.', [':s' => $get('shift')])];
                    } else {
                        $data['shift_id'] = $shifts[self::norm($get('shift'))];
                    }
                }
                if ($get('hire_date') !== '') {
                    $date = self::parseDate($get('hire_date'));
                    if ($date === null) {
                        $result['errors'][] = ['row' => $line, 'message' => __('Hire date ":d" not understood (use YYYY-MM-DD or DD/MM/YYYY).', [':d' => $get('hire_date')])];
                    } else {
                        $data['hire_date'] = $date;
                    }
                }
                if ($get('birth_date') !== '') {
                    $date = self::parseDate($get('birth_date'));
                    if ($date === null || $date >= today()) {
                        $result['errors'][] = ['row' => $line, 'message' => __('Birth date ":d" not understood (use YYYY-MM-DD or DD/MM/YYYY).', [':d' => $get('birth_date')])];
                    } elseif ($date !== birth_date(['national_id' => $get('national_id')])) { // else it is already in the national ID
                        $data['birth_date'] = $date;
                    }
                }
                foreach (['base_salary', 'allowances'] as $f) {
                    if ($get($f) !== '') {
                        $n = str_replace([',', ' ', '٬'], '', self::latinDigits($get($f)));
                        if (is_numeric($n) && (float) $n >= 0 && (float) $n < 1e10) {
                            $data[$f] = (float) $n;
                        } else {
                            $result['errors'][] = ['row' => $line, 'message' => __(':f ":v" is not a number.', [':f' => $f, ':v' => $get($f)])];
                        }
                    }
                }
                if ($get('device_pin') !== '') {
                    $pin = self::latinDigits($get('device_pin'));
                    if (!preg_match('/^[A-Za-z0-9]{1,24}$/', $pin)) {
                        $result['errors'][] = ['row' => $line, 'message' => __('Device PIN may contain only letters and numbers (max 24).')];
                    } else {
                        $data['device_pin'] = $pin;
                    }
                }
                if ($get('status') !== '') {
                    $data['status'] = in_array(self::norm($get('status')), ['inactive', 'غير نشط', 'موقوف', 'مستقيل', '0', 'no'], true) ? 'inactive' : 'active';
                }

                $existing = DB::one('SELECT id, device_pin, department_id FROM employees WHERE code = ?', [$code]);
                if (isset($data['device_pin']) && DB::val('SELECT id FROM employees WHERE device_pin = ? AND code <> ?', [$data['device_pin'], $code])) {
                    $result['errors'][] = ['row' => $line, 'message' => __('This device PIN is already used by another employee.') . ' (' . $data['device_pin'] . ')'];
                    unset($data['device_pin']);
                }
                if (isset($data['device_pin']) && $usedPins !== null) {
                    $usedPins[(string) $data['device_pin']] = true;   // not handed out to a later row
                }
                if ($existing) {
                    if ($data) {
                        DB::update('employees', $data, 'id = ?', [$existing['id']]);
                    }
                    $id = (int) $existing['id'];
                    if (isset($data['department_id']) && (int) $data['department_id'] !== (int) $existing['department_id']) {
                        LoginRole::follow($id, $existing['department_id'], Auth::user()); // their login moves with them
                    }
                    $result['updated']++;
                } else {
                    if (empty($data['first_name'])) {
                        $result['errors'][] = ['row' => $line, 'message' => __('First name is required.')];
                        $result['skipped']++;
                        continue;
                    }
                    $id = DB::insert('employees', ['code' => mb_substr($code, 0, 30)] + $data + ['hire_date' => null]);
                    if (empty($data['device_pin'])) {   // a number no terminal uses yet
                        DB::update('employees', ['device_pin' => DeviceService::pinFor($id, mb_substr($code, 0, 30), $usedPins)], 'id = ?', [$id]);
                    }
                    $result['created']++;
                }
                if (isset($data['device_pin']) && $data['device_pin'] !== $code && $data['device_pin'] !== ($existing['device_pin'] ?? null)) {
                    PinLink::chose((string) $data['device_pin'], $id);   // the sheet says so
                }
                $touched[$id] = $existing['device_pin'] ?? null;
                if ($get('team_leader') !== '') {
                    $leaders[$id] = [$get('team_leader'), $line];
                }
            } catch (\PDOException $e) { // a value the database refuses: this row is skipped, the others are saved
                $result['errors'][] = ['row' => $line, 'message' => self::saveError($e)];
                $result['skipped']++;
            }
        }

        // Team leaders are matched after all rows, so they may appear later in the sheet.
        foreach ($leaders as $id => [$leaderCode, $line]) {
            $leader = DB::val('SELECT id FROM employees WHERE code = ?', [$leaderCode]);
            if ($leader && (int) $leader !== $id) {
                DB::update('employees', ['team_leader_id' => $leader], 'id = ?', [$id]);
            } else {
                $result['errors'][] = ['row' => $line, 'message' => __('Team leader ":c" not found.', [':c' => $leaderCode])];
            }
        }
        foreach ($touched as $id => $oldPin) {
            $emp = DB::one('SELECT * FROM employees WHERE id = ?', [$id]);
            DB::run('UPDATE attendance_logs SET employee_id = ? WHERE employee_id IS NULL AND device_pin = ?', [$id, $emp['device_pin']]);
            DeviceService::syncEmployee($emp, $oldPin);
        }
        if ($touched) {
            PinLink::autoQuietly();
        }
        return $result;
    }

    /**
     * One row per punch (date + time, or a date-time column), or one row per day with check-in / check-out columns.
     *
     * @param list<list<string>> $rows
     * @return array{created:int,updated:int,skipped:int,errors:list<array{row:int,message:string}>}
     */
    public static function attendance(array $rows, ?int $userId): array
    {
        $result = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => []];
        [$headerRow, $map] = self::header($rows, self::ATTENDANCE_COLUMNS);
        $hasWho = isset($map['code']) || isset($map['device_pin']);
        $hasWhen = isset($map['datetime']) || (isset($map['date']) && (isset($map['time']) || isset($map['check_in']) || isset($map['check_out'])));
        if ($headerRow === null || !$hasWho || !$hasWhen) {
            $result['errors'][] = ['row' => 1, 'message' => __('Could not find the column titles. The sheet needs a "Code" (or "Device PIN") column and "Date" + "Time" (or "Check in" / "Check out") columns.')];
            return $result;
        }
        $byCode = []; // codes match whatever the capitals: "tst-001" finds TST-001
        foreach (DB::all('SELECT id, code FROM employees') as $e) {
            $byCode[mb_strtolower($e['code'])] = $e['id'];
        }
        $byPin = array_column(DB::all("SELECT id, device_pin FROM employees WHERE device_pin IS NOT NULL AND device_pin <> ''"), 'id', 'device_pin');
        $exists = DB::pdo()->prepare('SELECT 1 FROM attendance_logs WHERE employee_id = ? AND punch_time = ? LIMIT 1');

        foreach ($rows as $i => $row) {
            if ($i <= $headerRow || !array_filter($row, static fn ($v) => trim((string) $v) !== '')) {
                continue;
            }
            $line = $i + 1;
            $get = static fn (string $key) => isset($map[$key]) ? self::latinDigits(self::clean((string) ($row[$map[$key]] ?? ''))) : '';
            $codeId = $byCode[mb_strtolower($get('code'))] ?? null;
            $pinId = $byPin[$get('device_pin')] ?? null;
            if ($get('code') !== '' && $get('device_pin') !== '' && (!$codeId || $codeId != $pinId)) {
                $result['errors'][] = ['row' => $line, 'message' => __('Code and Device PIN must identify the same employee.')];
                $result['skipped']++;
                continue;
            }
            $emp = $codeId ?? $pinId;
            if (!$emp) {
                $result['errors'][] = ['row' => $line, 'message' => __('Employee ":c" not found.', [':c' => $get('code') ?: $get('device_pin')])];
                $result['skipped']++;
                continue;
            }
            $times = [];
            if ($get('datetime') !== '') {
                $times[] = self::parseDateTime($get('datetime'));
            } else {
                $date = self::parseDate($get('date'));
                if ($date === null) {
                    $result['errors'][] = ['row' => $line, 'message' => __('Date ":d" not understood.', [':d' => $get('date')])];
                    $result['skipped']++;
                    continue;
                }
                $in = $get('check_in') !== '' ? self::parseTime($get('check_in')) : null;
                foreach (['time', 'check_in', 'check_out'] as $col) {
                    if ($get($col) !== '') {
                        $t = self::parseTime($get($col));
                        $day = $col === 'check_out' && $in !== null && $t !== null && $t < $in
                            ? add_days($date, 1) : $date;
                        $times[] = $t !== null ? "$day $t" : null;
                    }
                }
            }
            foreach ($times as $dt) {
                if ($dt === null) {
                    $result['errors'][] = ['row' => $line, 'message' => __('Time not understood.')];
                    continue;
                }
                $exists->execute([$emp, $dt]);
                if ($exists->fetchColumn()) {
                    $result['skipped']++;
                    continue;
                }
                try {
                    DB::insert('attendance_logs', [
                        'employee_id' => $emp, 'punch_time' => $dt, 'source' => 'import',
                        'verify_mode' => 'import', 'created_by' => $userId,
                    ]);
                    $result['created']++;
                } catch (\PDOException $e) {
                    $result['errors'][] = ['row' => $line, 'message' => self::saveError($e)];
                    $result['skipped']++;
                }
            }
        }
        return $result;
    }

    /**
     * Finds the header row (within the first 10 rows) and maps field => column index.
     *
     * @return array{0:?int,1:array<string,int>}
     */
    private static function header(array $rows, array $columns): array
    {
        $aliases = [];
        foreach ($columns as $field => $names) {
            foreach ($names as $n) {
                $aliases[self::norm($n)] = $field;
            }
        }
        // A file exported from here has the names that the admin gave the columns
        foreach (['ar', 'en'] as $lang) {
            foreach (\App\Core\Lang::custom($lang) as $key => $name) {
                if (isset($aliases[self::norm((string) $key)])) {
                    $aliases[self::norm($name)] ??= $aliases[self::norm((string) $key)];
                }
            }
        }
        foreach (array_slice($rows, 0, 10, true) as $i => $row) {
            $map = [];
            foreach ($row as $col => $title) {
                $field = $aliases[self::norm((string) $title)] ?? null;
                if ($field !== null && !isset($map[$field])) {
                    $map[$field] = $col;
                }
            }
            if (count($map) >= 2) {
                return [$i, $map];
            }
        }
        return [null, []];
    }

    /** Lower-case, single spaces, Arabic letter variants and harakat unified, so "الاسم الاول" matches "الاسم الأوَّل". */
    /**
     * A full name as [first name, the rest], keeping compound Arabic first names whole:
     * "منة الله خالد حسن" → ["منة الله", "خالد حسن"], "عبد الله مدحت" → ["عبد الله", "مدحت"], "أبو بكر سامي" → ["أبو بكر", "سامي"].
     *
     * @return array{0:string,1:string}
     */
    public static function splitName(string $name): array
    {
        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [''];
        $compound = count($words) > 1 && (
            in_array(self::norm($words[0]), ['عبد', 'ابو'], true)
            || in_array(self::norm($words[1]), ['الله', 'الدين', 'الرحمن', 'الاسلام'], true)
        );
        $take = $compound ? 2 : 1;
        return [implode(' ', array_slice($words, 0, $take)), implode(' ', array_slice($words, $take))];
    }

    /** "CIB", "QNB", "Banque Misr", "Alex Bank", "بنك مصر", "مصرف أبوظبي الإسلامي" */
    public static function looksLikeBank(string $name): bool
    {
        return (bool) preg_match('/bank|banque|بنك|مصرف|\b(cib|qnb|nbe|hsbc|aaib|adib|saib|nbk|fab|nbd|bdc|ebe)\b/iu', $name);
    }

    public static function norm(string $s): string
    {
        $s = preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', self::clean($s)) ?? $s;
        $s = mb_strtolower(trim(preg_replace('/[\s_]+/u', ' ', $s) ?? ''));
        $s = str_replace(['أ', 'إ', 'آ', 'ة', 'ى', 'ـ'], ['ا', 'ا', 'ا', 'ه', 'ي', ''], $s);
        return trim($s, " :.*");
    }

    /**
     * A cell value without invisible marks (right-to-left / left-to-right marks, zero-width joiners, BOM), which text
     * copied from Word or a web page often carries, with no-break and other odd spaces turned into one normal space.
     */
    public static function clean(string $s): string
    {
        $s = preg_replace('/\p{Cf}+/u', '', $s) ?? $s;
        return trim(preg_replace('/[\p{Zs}\t]+/u', ' ', $s) ?? $s);
    }

    /**
     * The id of the row the database counts as the same name (its comparison ignores case, harakat and invisible
     * marks, and a second one would be refused), else a new row.
     *
     * @param array<string,mixed> $match columns that identify the row (name, and company_id for teams and branches)
     * @param array<string,mixed> $extra other columns for a new row
     */
    private static function findOrInsert(string $table, array $match, array $extra = []): int
    {
        $where = [];
        $params = [];
        foreach ($match as $column => $value) {
            $where[] = $value === null ? "`$column` IS NULL" : "`$column` = ?";
            if ($value !== null) {
                $params[] = $value;
            }
        }
        $id = DB::val("SELECT id FROM `$table` WHERE " . implode(' AND ', $where) . ' ORDER BY id LIMIT 1', $params);
        return $id ? (int) $id : DB::insert($table, $match + $extra);
    }

    /** What to tell HR when the database refuses a row. */
    private static function saveError(\PDOException $e): string
    {
        $code = (int) ($e->errorInfo[1] ?? 0);
        $text = (string) ($e->errorInfo[2] ?? $e->getMessage());
        return match (true) {
            $code === 1406 && (bool) preg_match("/column '([^']+)'/", $text, $m) => __('A value is too long for the column ":c". The row was skipped.', [':c' => $m[1]]),
            $code === 1062 && (bool) preg_match("/entry '([^']*)'/", $text, $m) => __('":v" is already used by another record. The row was skipped.', [':v' => $m[1]]),
            $code === 1264 => __('A number in this row is too large. The row was skipped.'),
            default => __('This row could not be saved (:m). The row was skipped.', [':m' => mb_substr($text, 0, 160)]),
        };
    }

    public static function latinDigits(string $s): string
    {
        return strtr($s, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']);
    }

    /** Accepts YYYY-MM-DD, DD/MM/YYYY, DD-MM-YYYY, DD.MM.YYYY (day first, as used in Egypt) or an Excel serial number. */
    public static function parseDate(string $v): ?string
    {
        $v = trim(self::latinDigits($v));
        if ($v === '') {
            return null;
        }
        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})/', $v, $m)) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{2,4})/', $v, $m)) {
            [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
            if ($mo > 12 && $d <= 12) {
                [$d, $mo] = [$mo, $d]; // clearly month/day order
            }
            if ($y < 100) {
                $y += 2000;
            }
        } elseif (is_numeric($v) && (float) $v > 20000 && (float) $v < 80000) {
            return substr(Xlsx::serialToDate((float) $v), 0, 10);
        } else {
            return null;
        }
        return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }

    /** "8:05", "08:05:30", "8:05 PM", "8:05 م" or an Excel fraction of a day → "H:i:s". */
    public static function parseTime(string $v): ?string
    {
        $v = trim(self::latinDigits($v));
        if (is_numeric($v) && (float) $v >= 0 && (float) $v < 1) {
            return Xlsx::serialToDate((float) $v);
        }
        if (preg_match('/(\d{1,2}):(\d{2})(?::(\d{2}))?\s*(am|pm|ص|م)?/iu', $v, $m)) {
            $h = (int) $m[1];
            $ampm = mb_strtolower($m[4] ?? '');
            if (in_array($ampm, ['pm', 'م'], true) && $h < 12) {
                $h += 12;
            } elseif (in_array($ampm, ['am', 'ص'], true) && $h === 12) {
                $h = 0;
            }
            $min = (int) $m[2];
            $sec = (int) ($m[3] ?? 0);
            return $h < 24 && $min < 60 && $sec < 60 ? sprintf('%02d:%02d:%02d', $h, $min, $sec) : null;
        }
        return null;
    }

    public static function parseDateTime(string $v): ?string
    {
        $v = trim(self::latinDigits($v));
        if (is_numeric($v) && (float) $v > 20000) {
            $dt = Xlsx::serialToDate((float) $v);
            return strlen($dt) === 10 ? "$dt 00:00:00" : $dt;
        }
        $date = self::parseDate($v);
        if ($date === null) {
            return null;
        }
        $rest = preg_replace('/^\S+\s*/', '', $v);
        $time = self::parseTime($rest);
        return $time !== null ? "$date $time" : null;
    }

    /** Template workbooks offered for download. */
    public static function template(string $kind): array
    {
        if ($kind === 'attendance') {
            return [['name' => 'Attendance', 'headers' => ['Code', 'Date', 'Check in', 'Check out'], 'rows' => [
                ['E001', today(), '8:58 AM', '5:05 PM'],
                ['E002', today(), '9:20 AM', '5:00 PM'],
            ]]];
        }
        return [['name' => 'Employees', 'headers' => [
            'Code', 'Name', 'Department', 'Client', 'Team', 'Branch', 'Job title', 'Hire date', 'Base salary', 'Allowances', 'Phone', 'Email',
            'National ID', 'Device PIN', 'Shift', 'Team leader code',
        ], 'rows' => [
            ['E001', 'Ahmed Hassan', 'Engineering', '', '', 'Cairo', 'Software Engineer', '2025-01-15', '24000', '2000', '01012345678', 'ahmed@example.com', '29801011234567', '1', 'General', ''],
            ['E002', 'Mona Adel', 'Collection', 'CIB', 'Active', 'Assiut', 'Collection Officer', '15/03/2025', '18000', '1000', '01098765432', '', '', '2', '', 'E001'],
        ]]];
    }
}
