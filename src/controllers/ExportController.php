<?php

namespace mutation\translate\controllers;

use CraftCms\Cms\Http\Responses\CpScreenResponse;
use Illuminate\Http\Request;
use mutation\translate\models\Settings;
use mutation\translate\services\ExportService;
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

        // E.g. "translations-forms-contact.csv" for the "forms/contact" category (Laravel adds an ASCII fallback name)
        $filename = 'translations-'.str_replace(['/', '\\'], '-', $category).'.csv';

        return response()->streamDownload(function () use ($csv) {
            echo $csv;
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
