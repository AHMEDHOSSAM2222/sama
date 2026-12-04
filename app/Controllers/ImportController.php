<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Services\Importer;
use App\Services\Xlsx;

/** Import employees / attendance from Excel or CSV. */
final class ImportController
{
    public function index(): void
    {
        Auth::requirePermission('import');
        view('import/index', ['title' => __('Import from Excel'), 'result' => null, 'kind' => null, 'xlsx' => Xlsx::available()]);
    }

    public function run(string $kind): void
    {
        $user = Auth::requirePermission('import');
        if (!in_array($kind, ['employees', 'attendance'], true)) {
            abort(404);
        }
        $file = $_FILES['file'] ?? null;
        $error = \App\Services\DocumentService::uploadError((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE));
        if ($error !== null || !is_uploaded_file((string) $file['tmp_name'])) {
            flash('error', $error ?? __('The upload failed. Please try again.'));
            redirect('/import');
        }
        try {
            $rows = Xlsx::read((string) $file['tmp_name'], (string) $file['name']);
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
            redirect('/import');
        }
        $result = $kind === 'employees' ? Importer::employees($rows) : Importer::attendance($rows, (int) $user['id']);
        view('import/index', [
            'title' => __('Import from Excel'),
            'result' => $result,
            'kind' => $kind,
            'fileName' => (string) $file['name'],
            'xlsx' => Xlsx::available(),
        ]);
    }

    public function template(string $kind): void
    {
        Auth::requirePermission('import');
        if (!in_array($kind, ['employees', 'attendance'], true)) {
            abort(404);
        }
        excel_download_sheets("$kind-template.xlsx", Importer::template($kind));
    }
}
