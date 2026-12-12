<?php

declare(strict_types=1);

namespace thekitchenagency\translations\controllers;

use Craft;
use craft\web\Controller;
use thekitchenagency\translations\Plugin;
use thekitchenagency\translations\web\assets\cp\CpAsset;
use yii\web\Response;

/**
 * Controller for exporting translations.
 */
class ExportController extends Controller
{
    public function actionIndex(): Response
    {
        $this->requirePermission(Plugin::PERMISSION_MANAGE_TRANSLATIONS);
        $this->getView()->registerAssetBundle(CpAsset::class);
        $settings = Plugin::getInstance()->getSettings();

        return $this->renderTemplate('tka-translations/export', [
            'pluginName' => $settings->pluginName,
            'title' => Craft::t('tka-translations', 'Export Translations'),
            'categories' => $settings->getCategories(),
            'selectedSubnavItem' => 'export',
        ]);
    }

    /**
     * Download exported CSV or JSON.
     */
    public function actionDownload(): Response
    {
        $this->requirePermission(Plugin::PERMISSION_MANAGE_TRANSLATIONS);

        $category = (string)$this->request->getParam('category', 'site');
        $allowedCategories = Plugin::getInstance()->getSettings()->getCategories();
        if (!in_array($category, $allowedCategories, true)) {
            $category = $allowedCategories[0] ?? 'site';
        }

        $format = strtolower((string)$this->request->getParam('format', 'csv'));
        if (!in_array($format, ['csv', 'json'], true)) {
            $format = 'csv';
        }

        $safeCategory = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $category) ?: 'site';
        $date = (new \DateTime())->format('Y-m-d');
        $filename = "translations-{$safeCategory}-{$date}.{$format}";

        if ($format === 'json') {
            $content = Plugin::getInstance()->importExport->exportJson($category);
            return $this->response->sendContentAsFile($content, $filename, [
                'mimeType' => 'application/json',
            ]);
        }

        $content = Plugin::getInstance()->importExport->exportCsv($category);
        return $this->response->sendContentAsFile($content, $filename, [
            'mimeType' => 'text/csv',
        ]);
    }
}
