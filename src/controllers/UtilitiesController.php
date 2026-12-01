<?php

namespace mutation\translate\controllers;

use CraftCms\Cms\Http\Responses\CpScreenResponse;
use mutation\translate\models\Settings;
use mutation\translate\services\ExportService;
use mutation\translate\services\ImportService;
use mutation\translate\services\MessagesService;
use mutation\translate\services\TemplateService;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\t;

class UtilitiesController extends Controller
{
    public function __construct(
        Settings $settings,
        private readonly TemplateService $template,
        private readonly ImportService $import,
        private readonly ExportService $export,
        private readonly MessagesService $messages,
    ) {
        parent::__construct($settings);
    }

    public function index(): CpScreenResponse
    {
        return $this->cpPage('Utilities', t('Utilities', category: 'translations-admin'), 'utilities');
    }

    public function missing(): Response
    {
        $count = $this->template->parseTemplates();

        return $this->asSuccess(t('{count} translation(s) imported.', ['count' => $count], 'translations-admin'));
    }

    public function import(): Response
    {
        $count = $this->import->importPhpTranslationsToDatabase();

        if (! is_int($count)) {
            return $this->asFailure(t('Translations couldn’t be imported to the database.', category: 'translations-admin'));
        }

        return $this->asSuccess(t('{count} translation(s) imported to the database.', ['count' => $count], 'translations-admin'));
    }

    public function export(): Response
    {
        $count = $this->export->exportDatabaseTranslationsToPhp();

        if (! is_int($count)) {
            return $this->asFailure(t('Translations couldn’t be exported to PHP files.', category: 'translations-admin'));
        }

        return $this->asSuccess(t('{count} translation(s) exported to PHP files.', ['count' => $count], 'translations-admin'));
    }

    public function delete(): Response
    {
        $this->messages->deleteAllMessages();

        return $this->asSuccess(t('All translations deleted.', category: 'translations-admin'));
    }
}
