<?php

namespace mutation\translate\controllers;

use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Url;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use mutation\translate\helpers\LocaleHelper;
use mutation\translate\helpers\PermissionHelper;
use mutation\translate\models\Settings;
use mutation\translate\services\ImportService;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function CraftCms\Cms\t;

class ImportController extends Controller
{
    public function __construct(
        Settings $settings,
        private readonly ImportService $import,
    ) {
        parent::__construct($settings);
    }

    public function index(Request $request): CpScreenResponse
    {
        return $this->cpPage('Import', t('Import', category: 'translations-admin'), 'import', [
            'categories' => $this->getCategoryOptions(),
            'languageHeaders' => $this->import->getLanguageHeaders(),
            'selectedCategory' => is_string($category = $request->input('category')) ? $category : '',
        ]);
    }

    public function import(Request $request): Response
    {
        $category = $this->getRequiredCategoryParam($request);
        $csvFile = $request->file('file');

        // Not several files (e.g. `file[]`)
        if (! $csvFile instanceof UploadedFile || ! $csvFile->isValid()) {
            return $this->importFailure(t('No csv file uploaded.', category: 'translations-admin'));
        }

        if (strtolower($csvFile->getClientOriginalExtension()) !== 'csv') {
            return $this->importFailure(t('The file isn’t a CSV file. Save it as CSV in your spreadsheet app (e.g. “CSV UTF-8” in Excel).', category: 'translations-admin'));
        }

        // The temp file keeps the .csv extension: the reader trusts it, otherwise it checks the MIME type, which can reject
        // valid files (e.g. UTF-16)
        $tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'translations-admin-'.bin2hex(random_bytes(8));
        $tempPath = $csvFile->move($tempDir, 'import.csv')->getPathname();

        try {
            // The languages the user can translate (see PermissionHelper::canSaveLanguage())
            $result = $this->import->importCsv($tempPath, $category, PermissionHelper::savableLanguages(LocaleHelper::getSiteLocaleIds()));
        } catch (InvalidArgumentException $e) {
            return $this->importFailure($e->getMessage());
        } catch (Throwable $e) {
            // E.g. a database error: an error message instead of an error page
            Log::error('The translations couldn’t be imported: '.$e->getMessage(), ['exception' => $e]);

            return $this->importFailure(t('The file couldn’t be imported.', category: 'translations-admin'));
        } finally {
            @unlink($tempPath);
            @rmdir($tempDir);
        }

        $notice = t(
            '{added, plural, =1{# translation} other{# translations}} added. {updated, plural, =1{# translation} other{# translations}} updated.',
            ['added' => $result['added'], 'updated' => $result['updated']],
            'translations-admin'
        );
        if ($result['created'] > 0) {
            $notice .= ' '.t('{created, plural, =1{# key} other{# keys}} created.', ['created' => $result['created']], 'translations-admin');
        }
        if (count($result['ignoredColumns']) > 0) {
            $notice .= ' '.t('Ignored columns: {columns}.', [
                'columns' => implode(', ', $result['ignoredColumns']),
            ], 'translations-admin');
        }

        // The category stays selected, to import other files in it
        return $this->asSuccess($notice, redirect: Url::cpUrl('translations-admin/import-messages', ['category' => $category]));
    }

    /**
     * The error of an import, also as an error of the file: the page keeps the chosen file to try again (without an error,
     * the redirect back would be a success for the page)
     */
    private function importFailure(string $message): Response
    {
        return $this->asFailure($message, ['errors' => ['file' => $message]]);
    }
}
