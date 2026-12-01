<?php

namespace mutation\translate\controllers;

use CraftCms\Cms\Http\Responses\CpScreenResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use mutation\translate\models\Settings;
use mutation\translate\services\ExportService;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\t;

class ExportController extends Controller
{
    public function __construct(
        Settings $settings,
        private readonly ExportService $export,
    ) {
        parent::__construct($settings);
    }

    public function index(): CpScreenResponse
    {
        return $this->cpPage('Export', t('Export', category: 'translations-admin'), 'export', [
            'categories' => $this->getCategoryOptions(),
        ]);
    }

    public function export(Request $request): Response
    {
        $category = $this->getRequiredCategoryParam($request);
        $sourceMessageIds = array_map('intval', (array) $request->input('sourceMessageId', []));

        $csv = $this->export->exportCsv($category, $sourceMessageIds);

        // E.g. "translations-forms-contact.csv" for the "forms/contact" category
        $filename = 'translations-' . str_replace(['/', '\\'], '-', $category) . '.csv';
        $fallback = Str::ascii($filename) ?: 'translations.csv';

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename, str_replace('%', '', $fallback)),
        ]);
    }
}
