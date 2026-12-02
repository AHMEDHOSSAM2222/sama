<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Services\DocumentService;

final class DocumentController
{
    /** HR uploads to an employee. */
    public function upload(string $id): void
    {
        $user = Auth::requireRole('admin', 'hr');
        $emp = DB::one('SELECT id FROM employees WHERE id = ?', [(int) $id]);
        if (!$emp) {
            abort(404, __('Employee not found.'));
        }
        $this->store((int) $emp['id'], (int) $user['id']);
        redirect('/employees/' . $emp['id'], ['tab' => 'documents']);
    }

    /** Employee uploads their own papers. */
    public function uploadOwn(): void
    {
        $user = Auth::requireEmployee();
        $this->store((int) $user['employee_id'], (int) $user['id']);
        redirect('/me/documents');
    }

    public function mine(): void
    {
        $user = Auth::requireEmployee();
        view('me/documents', [
            'title' => __('My documents'),
            'documents' => DB::all('SELECT * FROM employee_documents WHERE employee_id = ? ORDER BY created_at DESC', [$user['employee_id']]),
        ]);
    }

    /** View inline (PDF / image in the browser) or download with ?download=1. */
    public function show(string $id): void
    {
        Auth::requireLogin();
        $doc = DB::one('SELECT * FROM employee_documents WHERE id = ?', [(int) $id]);
        if (!$doc || (!Auth::isStaff() && (int) $doc['employee_id'] !== Auth::employeeId())) {
            abort(404, __('Document not found.'));
        }
        $path = DocumentService::path($doc);
        if (!is_file($path)) {
            abort(404, __('The file is missing from the storage folder.'));
        }
        $disposition = input('download') ? 'attachment' : 'inline';
        $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', $doc['original_name']);
        header('Content-Type: ' . $doc['mime']);
        header('Content-Length: ' . filesize($path));
        header("Content-Disposition: $disposition; filename=\"$ascii\"; filename*=UTF-8''" . rawurlencode($doc['original_name']));
        header('Cache-Control: private, no-store');
        header_remove('X-Frame-Options');
        header('X-Frame-Options: SAMEORIGIN');
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        readfile($path);
        exit;
    }

    public function delete(string $id): void
    {
        Auth::requireRole('admin', 'hr');
        $doc = DB::one('SELECT * FROM employee_documents WHERE id = ?', [(int) $id]);
        if ($doc) {
            DocumentService::delete($doc);
            flash('success', __('Document deleted.'));
        }
        back('/employees');
    }

    private function store(int $employeeId, int $userId): void
    {
        $file = $_FILES['file'] ?? null;
        $error = DocumentService::uploadError((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE));
        if ($error === null && !is_uploaded_file((string) $file['tmp_name'])) {
            $error = __('The upload failed. Please try again.');
        }
        if ($error !== null) {
            flash('error', $error);
            return;
        }
        try {
            DocumentService::store(
                $employeeId, (string) $file['tmp_name'], (string) $file['name'],
                (string) input('title', ''), (string) input('category', ''), (string) input('expires_on', ''), $userId
            );
            flash('success', __('Document uploaded.'));
        } catch (\DomainException $e) {
            flash('error', $e->getMessage());
        }
    }
}
