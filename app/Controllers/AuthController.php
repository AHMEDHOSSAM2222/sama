<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Lang;
use App\Services\Installer;
use App\Services\Registration;

final class AuthController
{
    public function showLogin(): void
    {
        if (!Installer::hasUsers()) {
            view('auth/setup', ['title' => __('Set up Sama HR')], 'layout_guest');
        }
        if (Auth::user()) {
            redirect('/');
        }
        view('auth/login', ['title' => __('Sign in')], 'layout_guest');
    }

    /** First-run setup: creates the tables, defaults and the first admin account. */
    public function setup(): void
    {
        if (Installer::hasUsers()) {
            abort(404);
        }
        $company = mb_substr((string) input('company_name', ''), 0, 120) ?: 'Sama Alwasl';
        $username = (string) input('username', '');
        $password = (string) ($_POST['password'] ?? '');
        $weekend = in_array(input('weekend'), ['5,6', '6,0', '0', '5'], true) ? (string) input('weekend') : '5,6';
        $error = match (true) {
            !preg_match('/^[A-Za-z0-9_.\-@]{3,60}$/', $username) => __('Username must be 3–60 characters (letters, numbers, . _ - @).'),
            strlen($password) < 8 => __('Password must be at least 8 characters.'),
            $password !== ($_POST['confirm_password'] ?? '') => __('Passwords do not match.'),
            default => null,
        };
        if ($error) {
            flash('error', $error);
            redirect('/login');
        }
        Installer::createSchema();
        Installer::migrate();
        Installer::seedDefaults($company, $weekend);
        Auth::login(Installer::createAdmin($username, $password));
        flash('success', __('Welcome! Add your departments, shifts and employees to get started.'));
        redirect('/');
    }

    public function login(): void
    {
        $username = (string) input('username', '');
        $result = Auth::attempt($username, (string) ($_POST['password'] ?? ''));
        if ($result !== true) {
            flash('error', $result);
            $_SESSION['old'] = ['username' => $username];
            redirect('/login');
        }
        unset($_SESSION['old']);
        $intended = $_SESSION['intended'] ?? null;
        unset($_SESSION['intended']);
        if (is_string($intended) && str_starts_with($intended, '/') && !str_starts_with($intended, '//') && !str_contains($intended, '\\')) {
            header('Location: ' . $intended);
            exit;
        }
        redirect('/');
    }

    /** Employees create their own login (employee code + national ID). Admin is created at setup, never here. */
    public function showRegister(): void
    {
        if (!Installer::hasUsers()) {
            redirect('/login');
        }
        if (Auth::user()) {
            redirect('/');
        }
        view('auth/register', ['title' => __('Create an account'), 'open' => Registration::enabled()], 'layout_guest');
    }

    public function register(): void
    {
        if (!Installer::hasUsers()) {
            redirect('/login');
        }
        $result = Registration::register(
            (string) input('employee_code', ''),
            (string) input('national_id', ''),
            (string) ($_POST['password'] ?? ''),
            (string) ($_POST['confirm_password'] ?? ''),
        );
        if (!$result['ok']) {
            flash('error', $result['error']);
            $_SESSION['old'] = ['employee_code' => (string) input('employee_code', '')];
            redirect('/register');
        }
        unset($_SESSION['old']);
        Auth::login($result['user_id']);
        flash('success', __('Welcome, :name! Your account is ready.', [':name' => $result['employee']['first_name']]) . ' '
            . __('Your username is :username (your fingerprint number): sign in with it and your password next time.', [':username' => $result['username']]));
        redirect('/me');
    }

    public function logout(): void
    {
        Auth::logout();
        redirect('/login');
    }

    public function lang(string $code): void
    {
        if (isset(Lang::SUPPORTED[$code])) {
            $_SESSION['lang'] = $code;
            setcookie('lang', $code, ['expires' => time() + 31536000, 'path' => '/', 'samesite' => 'Lax']);
        }
        back('/');
    }

    /** Light or dark look, remembered on this browser (the button in the top bar switches without reloading). */
    public function theme(string $mode): void
    {
        if (in_array($mode, ['light', 'dark'], true)) {
            setcookie('theme', $mode, ['expires' => time() + 31536000, 'path' => '/', 'samesite' => 'Lax']);
        }
        back('/');
    }

    public function account(): void
    {
        Auth::requireLogin();
        view('auth/account', ['title' => __('My account')]);
    }

    public function changePassword(): void
    {
        $user = Auth::requireLogin();
        $row = DB::one('SELECT password_hash FROM users WHERE id = ?', [$user['id']]);
        $new = (string) ($_POST['new_password'] ?? '');
        if (!password_verify((string) ($_POST['current_password'] ?? ''), $row['password_hash'])) {
            flash('error', __('Current password is incorrect.'));
        } elseif (strlen($new) < 8) {
            flash('error', __('Password must be at least 8 characters.'));
        } elseif ($new !== ($_POST['confirm_password'] ?? '')) {
            flash('error', __('Passwords do not match.'));
        } else {
            DB::update('users', ['password_hash' => password_hash($new, PASSWORD_DEFAULT)], 'id = ?', [$user['id']]);
            flash('success', __('Password changed.'));
        }
        redirect('/account');
    }
}
