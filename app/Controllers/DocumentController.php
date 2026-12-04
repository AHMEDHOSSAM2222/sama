<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Services\DocumentService;

final class DocumentController
{
    /** Only HR uploads employee papers; employees do not see or upload documents. */
    public function upload(string $id): void
    {
        $user = Auth::requirePermission('employees');
        $emp = DB::one('SELECT id FROM employees WHERE id = ?', [(int) $id]);
        if (!$emp) {
            abort(404, __('Employee not found.'));
        }
        $this->store((int) $emp['id'], (int) $user['id']);
        redirect('/employees/' . $emp['id'], ['tab' => 'documents']);
    }

    /** View inline (PDF / image in the browser) or download with ?download=1. Employee papers are HR's only. */
    public function show(string $id): void
    {
        Auth::requirePermission('employees');
        $doc = DB::one('SELECT * FROM employee_documents WHERE id = ?', [(int) $id]);
        if (!$doc) {
            abort(404, __('Document not found.'));
        }
        $path = DocumentService::path($doc);
        if (!is_file($path)) {
            abort(404, __('The file is missing from the storage folder.'));
        }
        send_file($path, $doc['mime'], $doc['original_name'], (bool) input('download'));
    }

    public function delete(string $id): void
    {
        Auth::requirePermission('employees');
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
