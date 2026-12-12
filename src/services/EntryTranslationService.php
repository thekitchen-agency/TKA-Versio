<?php

declare(strict_types=1);

namespace thekitchenagency\translations\services;

use Craft;
use craft\base\Element;
use craft\base\Field;
use craft\base\FieldInterface;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\fields\Table;
use craft\helpers\ElementHelper;
use craft\helpers\StringHelper;
use craft\models\Section;
use craft\models\Site;
use thekitchenagency\translations\Plugin;
use yii\base\Component;
use Exception;

/**
 * Service for side-by-side multi-site entry translations.
 */
class EntryTranslationService extends Component
{
    /**
     * Get all sections eligible for side-by-side translation.
     *
     * @return array<int, array{id: int, name: string, handle: string, type: string, sites: array}>
     */
    public function getTranslatableSections(): array
    {
        $settings = Plugin::getInstance()->getSettings();
        $configuredHandles = $settings->translatableSections;

        $sections = Craft::$app->getEntries()->getAllSections();
        $allSites = Craft::$app->getSites()->getAllSites();
        $siteMap = [];
        foreach ($allSites as $s) {
            $siteMap[$s->id] = [
                'id' => $s->id,
                'name' => $s->name,
                'handle' => $s->handle,
                'language' => $s->language,
            ];
        }

        $result = [];
        foreach ($sections as $section) {
            // Check if section is enabled for more than 1 site
            $siteSettings = $section->getSiteSettings();
            if (count($siteSettings) < 2) {
                continue;
            }

            if (!empty($configuredHandles) && !in_array($section->handle, $configuredHandles, true)) {
                continue;
            }

            $sectionSites = [];
            foreach ($siteSettings as $ss) {
                if (isset($siteMap[$ss->siteId])) {
                    $sectionSites[] = $siteMap[$ss->siteId];
                }
            }

            $result[] = [
                'id' => (int)$section->id,
                'name' => $section->name,
                'handle' => $section->handle,
                'type' => $section->type,
                'sites' => $sectionSites,
            ];
        }

        return $result;
    }

    /**
     * Get paginated list of entries for a section with translation status.
     *
     * @return array{items: array, total: int, page: int, perPage: int, totalPages: int}
     */
    public function getEntries(int $sectionId, int $sourceSiteId, int $targetSiteId, array $params = []): array
    {
        $page = max(1, (int)($params['page'] ?? 1));
        $perPage = max(10, min(100, (int)($params['perPage'] ?? 25)));
        $search = trim((string)($params['search'] ?? ''));
        $status = (string)($params['status'] ?? 'all'); // 'all', 'translated', 'missing'

        $query = Entry::find()
            ->sectionId($sectionId)
            ->siteId($sourceSiteId)
            ->status(null);

        if ($search !== '') {
            $query->search($search);
        }

        $total = (int)$query->count();
        $totalPages = max(1, (int)ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;

        $sourceEntries = $query
            ->offset($offset)
            ->limit($perPage)
            ->all();

        $entryIds = array_map(fn(Entry $e) => $e->id, $sourceEntries);

        // Fetch corresponding target entries in bulk
        $targetEntriesMap = [];
        if (!empty($entryIds)) {
            $targetEntries = Entry::find()
                ->id($entryIds)
                ->siteId($targetSiteId)
                ->status(null)
                ->all();

            foreach ($targetEntries as $te) {
                $targetEntriesMap[$te->id] = $te;
            }
        }

        $items = [];
        foreach ($sourceEntries as $se) {
            /** @var Entry|null $te */
            $te = $targetEntriesMap[$se->id] ?? null;

            $progress = $this->calculateEntryTranslationProgress($se, $te, $sourceSiteId, $targetSiteId);

            if ($status === 'untranslated' && $progress['status'] !== 'untranslated') {
                continue;
            }
            if ($status === 'missing' && $progress['status'] !== 'untranslated') {
                continue;
            }
            if ($status === 'partial' && $progress['status'] !== 'partial') {
                continue;
            }
            if ($status === 'translated' && $progress['status'] !== 'translated') {
                continue;
            }

            $hasTarget = $te !== null;
            $isTargetEnabled = $hasTarget && $te->enabled && $te->getEnabledForSite($targetSiteId);
            $targetTitle = $te ? (string)$te->title : '';

            $items[] = [
                'id' => (int)$se->id,
                'title' => (string)$se->title,
                'slug' => (string)$se->slug,
                'sourceEnabled' => (bool)$se->enabled,
                'postDate' => $se->postDate ? $se->postDate->format('Y-m-d H:i') : null,
                'targetTitle' => $targetTitle,
                'targetSlug' => $te ? (string)$te->slug : '',
                'targetEnabled' => $isTargetEnabled,
                'hasTargetVersion' => $hasTarget,
                'totalFields' => $progress['total'],
                'translatedFields' => $progress['translated'],
                'progressPercent' => $progress['percent'],
                'status' => $progress['status'],
                'isTranslated' => $progress['status'] === 'translated',
            ];
        }

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'totalPages' => $totalPages,
        ];
    }

    /**
     * Calculate translation progress by comparing source and target content fields and matrix blocks.
     *
     * @return array{total: int, translated: int, percent: int, status: string}
     */
    public function calculateEntryTranslationProgress(Entry $sourceEntry, ?Entry $targetEntry, int $sourceSiteId, int $targetSiteId): array
    {
        $comparison = $this->getEntryComparisonData($sourceEntry->id, $sourceSiteId, $targetSiteId);
        if (!$comparison) {
            return [
                'total' => 1,
                'translated' => 0,
                'percent' => 0,
                'status' => 'untranslated',
            ];
        }

        if (!$targetEntry) {
            $total = 0;
            $translated = 0;
            foreach ($comparison['fields'] as $f) {
                if ($f['handle'] !== 'slug' && trim(strip_tags((string)$f['sourceValue'])) !== '') {
                    $total++;
                }
            }
            foreach ($comparison['matrixFields'] as $m) {
                $this->countMatrixBlocksProgress($m['blocks'] ?? [], $total, $translated, false);
            }

            return [
                'total' => max(1, $total),
                'translated' => 0,
                'percent' => 0,
                'status' => 'untranslated',
            ];
        }

        $totalFields = 0;
        $translatedFields = 0;

        // 1. Standard Fields (Title, custom text/HTML/link fields)
        foreach ($comparison['fields'] as $field) {
            if ($field['handle'] === 'slug') {
                continue;
            }
            $src = trim(strip_tags((string)$field['sourceValue']));
            $tgt = trim(strip_tags((string)$field['targetValue']));

            if ($src !== '') {
                $totalFields++;
                if ($tgt !== '' && $tgt !== $src) {
                    $translatedFields++;
                }
            }
        }

        // 2. Matrix Blocks (including nested matrices)
        foreach ($comparison['matrixFields'] as $mField) {
            $this->countMatrixBlocksProgress($mField['blocks'] ?? [], $totalFields, $translatedFields, true);
        }

        $totalFields = max(1, $totalFields);
        $percent = (int)round(($translatedFields / $totalFields) * 100);

        $status = 'untranslated';
        if ($translatedFields === $totalFields) {
            $status = 'translated';
        } elseif ($translatedFields > 0) {
            $status = 'partial';
        }

        return [
            'total' => $totalFields,
            'translated' => $translatedFields,
            'percent' => $percent,
            'status' => $status,
        ];
    }

    /**
     * Recursively count translatable/translated fields across Matrix blocks and nested Matrix fields.
     */
    protected function countMatrixBlocksProgress(array $blocks, int &$totalFields, int &$translatedFields, bool $compareTarget): void
    {
        foreach ($blocks as $block) {
            foreach ($block['fields'] ?? [] as $bField) {
                $bSrc = trim(strip_tags((string)($bField['sourceValue'] ?? '')));
                if ($bSrc !== '') {
                    $totalFields++;
                    if ($compareTarget) {
                        $bTgt = trim(strip_tags((string)($bField['targetValue'] ?? '')));
                        if ($bTgt !== '' && $bTgt !== $bSrc) {
                            $translatedFields++;
                        }
                    }
                }
            }

            foreach ($block['nestedMatrixFields'] ?? [] as $nestedMatrix) {
                $this->countMatrixBlocksProgress($nestedMatrix['blocks'] ?? [], $totalFields, $translatedFields, $compareTarget);
            }
        }
    }

    /**
     * Get detailed field comparison data between source and target site versions of an entry.
     */
    public function getEntryComparisonData(int $entryId, int $sourceSiteId, int $targetSiteId): ?array
    {
        /** @var Entry|null $sourceEntry */
        $sourceEntry = Entry::find()
            ->id($entryId)
            ->siteId($sourceSiteId)
            ->status(null)
            ->one();

        if (!$sourceEntry) {
            return null;
        }

        /** @var Entry|null $targetEntry */
        $targetEntry = Entry::find()
            ->id($entryId)
            ->siteId($targetSiteId)
            ->status(null)
            ->one();

        $sourceSite = Craft::$app->getSites()->getSiteById($sourceSiteId);
        $targetSite = Craft::$app->getSites()->getSiteById($targetSiteId);

        $entryType = $sourceEntry->getType();
        $fieldLayout = $entryType->getFieldLayout();

        // Extract Standard & Custom Fields in layout tab order
        $fieldsData = [];
        $matrixFieldsData = [];

        $tabs = $fieldLayout->getTabs();
        $firstTabName = !empty($tabs) ? $tabs[0]->name : Craft::t('app', 'Content');
        $titleAdded = false;
        $slugAdded = false;

        $buildSlugField = static fn(string $tabName): array => [
            'handle' => 'slug',
            'name' => Craft::t('app', 'Slug'),
            'type' => 'slug',
            'isCore' => true,
            'tabName' => $tabName,
            'sourceValue' => (string)$sourceEntry->slug,
            'targetValue' => $targetEntry ? (string)$targetEntry->slug : '',
            'translatable' => true,
        ];

        foreach ($tabs as $tab) {
            foreach ($tab->getElements() as $el) {
                if ($el instanceof EntryTitleField && $entryType->hasTitleField && !$titleAdded) {
                    $fieldsData[] = [
                        'handle' => 'title',
                        'name' => trim((string)($el->label($sourceEntry) ?: Craft::t('app', 'Title'))),
                        'type' => 'text',
                        'isCore' => true,
                        'tabName' => $tab->name,
                        'sourceValue' => (string)$sourceEntry->title,
                        'targetValue' => $targetEntry ? (string)$targetEntry->title : '',
                        'translatable' => $entryType->titleTranslationMethod !== Field::TRANSLATION_METHOD_NONE,
                    ];
                    $fieldsData[] = $buildSlugField($tab->name);
                    $titleAdded = true;
                    $slugAdded = true;
                    continue;
                }

                if ($el instanceof CustomField) {
                    $field = $el->getField();
                    $label = trim((string)($el->label($sourceEntry) ?: $field->name));

                    if ($field instanceof Matrix) {
                        $matrixData = $this->extractMatrixComparison($field, $sourceEntry, $targetEntry, $sourceSiteId, $targetSiteId, $label, $tab->name);
                        if (!empty($matrixData)) {
                            $matrixFieldsData[] = $matrixData;
                        }
                        continue;
                    }

                    $fieldInfo = $this->extractFieldComparison($field, $sourceEntry, $targetEntry, $label, $tab->name);
                    if ($fieldInfo !== null) {
                        $fieldsData[] = $fieldInfo;
                    }
                }
            }
        }

        if ($entryType->hasTitleField && !$titleAdded) {
            $fallbackTitle = [
                'handle' => 'title',
                'name' => Craft::t('app', 'Title'),
                'type' => 'text',
                'isCore' => true,
                'tabName' => $firstTabName,
                'sourceValue' => (string)$sourceEntry->title,
                'targetValue' => $targetEntry ? (string)$targetEntry->title : '',
                'translatable' => $entryType->titleTranslationMethod !== Field::TRANSLATION_METHOD_NONE,
            ];
            array_unshift($fieldsData, $fallbackTitle, $buildSlugField($firstTabName));
            $slugAdded = true;
        } elseif (!$slugAdded) {
            array_unshift($fieldsData, $buildSlugField($firstTabName));
        }

        return [
            'entry' => [
                'id' => (int)$sourceEntry->id,
                'title' => (string)$sourceEntry->title,
                'sectionId' => (int)$sourceEntry->sectionId,
                'sectionName' => $sourceEntry->getSection()->name,
                'typeId' => (int)$entryType->id,
                'typeName' => $entryType->name,
                'cpEditUrl' => $sourceEntry->getCpEditUrl(),
            ],
            'sourceSite' => [
                'id' => $sourceSite->id,
                'name' => $sourceSite->name,
                'language' => $sourceSite->language,
            ],
            'targetSite' => [
                'id' => $targetSite->id,
                'name' => $targetSite->name,
                'language' => $targetSite->language,
            ],
            'fields' => $fieldsData,
            'matrixFields' => $matrixFieldsData,
        ];
    }

    /**
     * Extract comparison for a single custom field.
     */
    protected function extractFieldComparison(
        FieldInterface $field,
        Entry $sourceEntry,
        ?Entry $targetEntry,
        ?string $customLabel = null,
        ?string $tabName = null
    ): ?array {
        $handle = $field->handle;
        $class = get_class($field);
        $label = ($customLabel !== null && $customLabel !== '') ? $customLabel : $field->name;
        $translatable = $field->translationMethod !== Field::TRANSLATION_METHOD_NONE;

        $sourceVal = $sourceEntry->getFieldValue($handle);
        $targetVal = $targetEntry ? $targetEntry->getFieldValue($handle) : null;

        // Rich text (CKEditor / Redactor)
        if (str_contains(strtolower($class), 'ckeditor') || str_contains(strtolower($class), 'redactor') || str_contains(strtolower($class), 'richtext')) {
            return [
                'handle' => $handle,
                'name' => $label,
                'type' => 'html',
                'isCore' => false,
                'tabName' => $tabName,
                'sourceValue' => (string)($sourceVal ?? ''),
                'targetValue' => (string)($targetVal ?? ''),
                'translatable' => $translatable,
            ];
        }

        // Plain text & Textarea
        if ($field instanceof PlainText) {
            $isMultiline = (bool)($field->multiline ?? false);
            return [
                'handle' => $handle,
                'name' => $label,
                'type' => $isMultiline ? 'textarea' : 'text',
                'isCore' => false,
                'tabName' => $tabName,
                'sourceValue' => (string)($sourceVal ?? ''),
                'targetValue' => (string)($targetVal ?? ''),
                'translatable' => $translatable,
            ];
        }

        // Nexus Link field (translatable custom button/link label)
        if (
            str_contains(strtolower($class), 'nexus')
            || (is_object($sourceVal) && property_exists($sourceVal, 'customText') && method_exists($sourceVal, 'getIsEmpty'))
        ) {
            $sourceText = (is_object($sourceVal) && property_exists($sourceVal, 'customText'))
                ? (string)($sourceVal->customText ?? '')
                : '';
            $targetText = (is_object($targetVal) && property_exists($targetVal, 'customText'))
                ? (string)($targetVal->customText ?? '')
                : '';
            $linkMeta = (is_object($sourceVal) && method_exists($sourceVal, 'getUrl'))
                ? (string)($sourceVal->getUrl() ?? '')
                : '';

            return [
                'handle' => $handle,
                'name' => $label,
                'type' => 'link',
                'isCore' => false,
                'tabName' => $tabName,
                'meta' => $linkMeta,
                'sourceValue' => $sourceText,
                'targetValue' => $targetText,
                'translatable' => $translatable,
            ];
        }

        // If it's a simple scalar string
        if (is_string($sourceVal)) {
            return [
                'handle' => $handle,
                'name' => $label,
                'type' => strlen($sourceVal) > 80 || str_contains($sourceVal, "\n") ? 'textarea' : 'text',
                'isCore' => false,
                'tabName' => $tabName,
                'sourceValue' => (string)$sourceVal,
                'targetValue' => (string)($targetVal ?? ''),
                'translatable' => $translatable,
            ];
        }

        return null;
    }

    /**
     * Extract Matrix / Page Builder blocks comparison (Craft 5 native nested entries).
     */
    protected function extractMatrixComparison(
        Matrix $matrixField,
        Entry $sourceEntry,
        ?Entry $targetEntry,
        int $sourceSiteId,
        int $targetSiteId,
        ?string $customLabel = null,
        ?string $tabName = null
    ): array {
        $handle = $matrixField->handle;
        $label = ($customLabel !== null && $customLabel !== '') ? $customLabel : $matrixField->name;

        $sourceBlocksQuery = $sourceEntry->getFieldValue($handle);
        $sourceBlocks = $sourceBlocksQuery ? $sourceBlocksQuery->all() : [];

        $targetBlocksQuery = $targetEntry ? $targetEntry->getFieldValue($handle) : null;
        $targetBlocks = $targetBlocksQuery ? $targetBlocksQuery->all() : [];

        $targetBlocksMap = [];
        $targetBlocksById = [];
        foreach ($targetBlocks as $idx => $tb) {
            $targetBlocksMap[$idx] = $tb;
            $targetBlocksById[$tb->id] = $tb;
            if ($tb->canonicalId) {
                $targetBlocksById[$tb->canonicalId] = $tb;
            }
        }

        $blocks = [];
        foreach ($sourceBlocks as $index => $sourceBlock) {
            /** @var Entry $sourceBlock */
            $targetBlock = $targetBlocksById[$sourceBlock->id] ?? ($targetBlocksMap[$index] ?? null);

            $blockType = $sourceBlock->getType();
            $blockLayout = $blockType->getFieldLayout();

            $blockFields = [];
            $blockNestedMatrices = [];
            $titleAdded = false;
            $tabs = $blockLayout->getTabs();
            $firstBlockTabName = !empty($tabs) ? $tabs[0]->name : Craft::t('app', 'Content');

            foreach ($tabs as $tab) {
                foreach ($tab->getElements() as $el) {
                    if ($el instanceof EntryTitleField && $blockType->hasTitleField && !$titleAdded) {
                        $blockFields[] = [
                            'handle' => 'title',
                            'name' => trim((string)($el->label($sourceBlock) ?: Craft::t('app', 'Title'))),
                            'type' => 'text',
                            'isCore' => true,
                            'tabName' => $tab->name,
                            'sourceValue' => (string)($sourceBlock->title ?? ''),
                            'targetValue' => $targetBlock ? (string)($targetBlock->title ?? '') : '',
                            'translatable' => $blockType->titleTranslationMethod !== Field::TRANSLATION_METHOD_NONE,
                        ];
                        $titleAdded = true;
                        continue;
                    }

                    if ($el instanceof CustomField) {
                        $bField = $el->getField();
                        $bLabel = trim((string)($el->label($sourceBlock) ?: $bField->name));

                        if ($bField instanceof Matrix) {
                            $nestedMatrix = $this->extractMatrixComparison(
                                $bField,
                                $sourceBlock,
                                $targetBlock,
                                $sourceSiteId,
                                $targetSiteId,
                                $bLabel,
                                $tab->name
                            );
                            if (!empty($nestedMatrix['blocks'])) {
                                $blockNestedMatrices[] = $nestedMatrix;
                            }
                            continue;
                        }

                        $bInfo = $this->extractFieldComparison($bField, $sourceBlock, $targetBlock, $bLabel, $tab->name);
                        if ($bInfo !== null) {
                            $blockFields[] = $bInfo;
                        }
                    }
                }
            }

            if ($blockType->hasTitleField && !$titleAdded) {
                array_unshift($blockFields, [
                    'handle' => 'title',
                    'name' => Craft::t('app', 'Title'),
                    'type' => 'text',
                    'isCore' => true,
                    'tabName' => $firstBlockTabName,
                    'sourceValue' => (string)($sourceBlock->title ?? ''),
                    'targetValue' => $targetBlock ? (string)($targetBlock->title ?? '') : '',
                    'translatable' => $blockType->titleTranslationMethod !== Field::TRANSLATION_METHOD_NONE,
                ]);
            }

            if (!empty($blockFields) || !empty($blockNestedMatrices)) {
                $blocks[] = [
                    'index' => $index,
                    'sourceId' => (int)$sourceBlock->id,
                    'targetId' => $targetBlock ? (int)$targetBlock->id : null,
                    'typeHandle' => $blockType->handle,
                    'typeName' => $blockType->name,
                    'fields' => $blockFields,
                    'nestedMatrixFields' => $blockNestedMatrices,
                ];
            }
        }

        return [
            'handle' => $handle,
            'name' => $label,
            'tabName' => $tabName,
            'blocks' => $blocks,
        ];
    }

    /**
     * Save target entry translations.
     */
    public function saveTargetEntry(int $entryId, int $targetSiteId, array $data): bool
    {
        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;
        $fallbackSiteId = $primarySiteId !== $targetSiteId ? $primarySiteId : '*';

        /** @var Entry|null $sourceEntry */
        $sourceEntry = Entry::find()
            ->id($entryId)
            ->siteId($fallbackSiteId)
            ->status(null)
            ->one()
            ?: Entry::find()->id($entryId)->siteId('*')->status(null)->one();

        /** @var Entry|null $targetEntry */
        $targetEntry = Entry::find()
            ->id($entryId)
            ->siteId($targetSiteId)
            ->status(null)
            ->one();

        if (!$targetEntry) {
            if (!$sourceEntry) {
                throw new Exception("Source entry [{$entryId}] not found.");
            }

            $targetEntry = Craft::$app->getEntries()->getEntryById($entryId, $targetSiteId);
            if (!$targetEntry) {
                $targetEntry = clone $sourceEntry;
                $targetEntry->siteId = $targetSiteId;
            }
        }

        // Set Title
        if (isset($data['title']) && trim((string)$data['title']) !== '') {
            $targetEntry->title = trim((string)$data['title']);
        }

        // Set Slug
        if (isset($data['slug']) && trim((string)$data['slug']) !== '') {
            $targetEntry->slug = ElementHelper::generateSlug(trim((string)$data['slug']));
        } elseif (!empty($targetEntry->title) && empty($targetEntry->slug)) {
            $targetEntry->slug = ElementHelper::generateSlug($targetEntry->title);
        }

        // Set Custom Fields
        if (isset($data['fields']) && is_array($data['fields'])) {
            foreach ($data['fields'] as $fieldHandle => $fieldValue) {
                $this->applyFieldValueToElement($targetEntry, $sourceEntry, (string)$fieldHandle, $fieldValue);
            }
        }

        // Ensure target entry is enabled for the target site
        $targetEntry->setEnabledForSite(true);

        // Save target entry for the target site only, without propagating to other sites
        if (!Craft::$app->getElements()->saveElement($targetEntry, false, false)) {
            $errors = $targetEntry->getFirstErrors();
            throw new Exception(Craft::t('tka-translations', 'Failed to save target entry: {errors}', [
                'errors' => implode(', ', $errors),
            ]));
        }

        // Set and save Matrix Blocks Fields (including nested Matrix fields)
        if (isset($data['matrix']) && is_array($data['matrix'])) {
            foreach ($data['matrix'] as $matrixHandle => $blocksData) {
                if (!is_array($blocksData)) {
                    continue;
                }
                $this->saveMatrixBlocks($targetEntry, $sourceEntry, (string)$matrixHandle, $blocksData, $targetSiteId);
            }
        }

        return true;
    }

    /**
     * Apply a single translated value (native title, Nexus link customText, or regular field) to an Entry element.
     */
    protected function applyFieldValueToElement(Entry $targetElement, ?Entry $sourceElement, string $handle, mixed $value): void
    {
        if ($handle === 'title') {
            $targetElement->title = trim((string)$value);
            return;
        }

        $field = $targetElement->getFieldLayout()?->getFieldByHandle($handle);
        if ($field && str_contains(strtolower(get_class($field)), 'nexus')) {
            $link = $targetElement->getFieldValue($handle);
            if (!is_object($link) || (method_exists($link, 'getIsEmpty') && $link->getIsEmpty())) {
                $sourceLink = $sourceElement ? $sourceElement->getFieldValue($handle) : null;
                if (is_object($sourceLink)) {
                    $link = $sourceLink;
                }
            }
            if (is_object($link) && property_exists($link, 'customText')) {
                $updatedLink = clone $link;
                $updatedLink->customText = (string)$value;
                $targetElement->setFieldValue($handle, $updatedLink);
                return;
            }
        }

        $targetElement->setFieldValue($handle, $value);
    }

    /**
     * Recursively save translated fields for Matrix blocks and any nested Matrix blocks.
     */
    protected function saveMatrixBlocks(
        Entry $ownerTargetEntry,
        ?Entry $ownerSourceEntry,
        string $matrixHandle,
        array $blocksData,
        int $targetSiteId
    ): void {
        $targetBlocksQuery = $ownerTargetEntry->getFieldValue($matrixHandle);
        if (!$targetBlocksQuery) {
            return;
        }

        $targetBlocks = $targetBlocksQuery->all();
        $targetBlocksById = [];
        foreach ($targetBlocks as $tb) {
            $targetBlocksById[(int)$tb->id] = $tb;
            if ($tb->canonicalId) {
                $targetBlocksById[(int)$tb->canonicalId] = $tb;
            }
        }

        $sourceBlocksQuery = $ownerSourceEntry ? $ownerSourceEntry->getFieldValue($matrixHandle) : null;
        $sourceBlocks = $sourceBlocksQuery ? $sourceBlocksQuery->all() : [];
        $sourceBlocksById = [];
        foreach ($sourceBlocks as $sb) {
            $sourceBlocksById[(int)$sb->id] = $sb;
        }

        foreach ($blocksData as $blockIndex => $blockValues) {
            if (!is_array($blockValues)) {
                continue;
            }

            $nestedData = (isset($blockValues['_nested']) && is_array($blockValues['_nested']))
                ? $blockValues['_nested']
                : null;
            unset($blockValues['_nested']);

            $explicitBlockId = (isset($blockValues['_blockId']) && is_numeric($blockValues['_blockId']))
                ? (int)$blockValues['_blockId']
                : null;
            unset($blockValues['_blockId']);

            /** @var Entry|null $targetBlock */
            $targetBlock = null;
            if ($explicitBlockId !== null && isset($targetBlocksById[$explicitBlockId])) {
                $targetBlock = $targetBlocksById[$explicitBlockId];
            } elseif (is_numeric($blockIndex) && isset($targetBlocks[(int)$blockIndex])) {
                $targetBlock = $targetBlocks[(int)$blockIndex];
            } elseif (is_numeric($blockIndex) && isset($targetBlocksById[(int)$blockIndex])) {
                $targetBlock = $targetBlocksById[(int)$blockIndex];
            }

            if (!$targetBlock) {
                continue;
            }

            $sourceBlock = $sourceBlocksById[(int)$targetBlock->id]
                ?? ($targetBlock->canonicalId ? ($sourceBlocksById[(int)$targetBlock->canonicalId] ?? null) : null)
                ?? (is_numeric($blockIndex) ? ($sourceBlocks[(int)$blockIndex] ?? null) : null);

            if ((int)$targetBlock->siteId !== $targetSiteId) {
                $localizedBlock = Craft::$app->getEntries()->getEntryById($targetBlock->id, $targetSiteId);
                if ($localizedBlock) {
                    $targetBlock = $localizedBlock;
                } else {
                    $targetBlock->siteId = $targetSiteId;
                }
            }

            if (!empty($blockValues)) {
                foreach ($blockValues as $bHandle => $bVal) {
                    $this->applyFieldValueToElement($targetBlock, $sourceBlock, (string)$bHandle, $bVal);
                }
                $targetBlock->setEnabledForSite(true);
                // Save block for target site only, without propagating to other sites
                if (!Craft::$app->getElements()->saveElement($targetBlock, false, false)) {
                    $errors = $targetBlock->getFirstErrors();
                    throw new Exception(Craft::t('tka-translations', 'Failed to save block #{index} ({type}): {errors}', [
                        'index' => is_numeric($blockIndex) ? (int)$blockIndex + 1 : $blockIndex,
                        'type' => $targetBlock->getType()->name,
                        'errors' => implode(', ', $errors),
                    ]));
                }
            }

            if ($nestedData !== null) {
                foreach ($nestedData as $nestedHandle => $nestedBlocksData) {
                    if (!is_array($nestedBlocksData)) {
                        continue;
                    }
                    $this->saveMatrixBlocks($targetBlock, $sourceBlock, (string)$nestedHandle, $nestedBlocksData, $targetSiteId);
                }
            }
        }
    }

    /**
     * AI Translate all text fields in an entry from source site to target site.
     *
     * @return array{title: string, slug: string, fields: array, matrix: array}
     */
    public function aiTranslateEntryFields(int $entryId, int $sourceSiteId, int $targetSiteId, ?string $provider = null): ?array
    {
        $comparison = $this->getEntryComparisonData($entryId, $sourceSiteId, $targetSiteId);
        if (!$comparison) {
            return null;
        }

        $sourceLang = $comparison['sourceSite']['language'];
        $targetLang = $comparison['targetSite']['language'];
        $ai = Plugin::getInstance()->ai;

        $translatedData = [
            'title' => '',
            'slug' => '',
            'fields' => [],
            'matrix' => [],
        ];

        // 1. Translate Standard Fields
        foreach ($comparison['fields'] as $field) {
            $srcVal = trim((string)$field['sourceValue']);
            if ($srcVal === '') {
                continue;
            }

            if ($field['handle'] === 'title') {
                $translatedTitle = $ai->translate($srcVal, $targetLang, $sourceLang, $provider);
                if ($translatedTitle) {
                    $translatedData['title'] = $translatedTitle;
                    $translatedData['slug'] = ElementHelper::generateSlug($translatedTitle);
                }
            } elseif ($field['handle'] === 'slug') {
                // Slug is derived from title
            } else {
                $translatedVal = $ai->translate($srcVal, $targetLang, $sourceLang, $provider);
                if ($translatedVal !== null) {
                    $translatedData['fields'][$field['handle']] = $translatedVal;
                }
            }
        }

        // 2. Translate Matrix Fields (recursively)
        foreach ($comparison['matrixFields'] as $mField) {
            $mHandle = $mField['handle'];
            $translatedData['matrix'][$mHandle] = $this->aiTranslateBlocks(
                $mField['blocks'] ?? [],
                $ai,
                $targetLang,
                $sourceLang,
                $provider
            );
        }

        return $translatedData;
    }

    /**
     * Recursively AI-translate fields across Matrix blocks and nested Matrix fields.
     */
    protected function aiTranslateBlocks(
        array $blocks,
        $ai,
        string $targetLang,
        string $sourceLang,
        ?string $provider
    ): array {
        $result = [];
        foreach ($blocks as $block) {
            $bIdx = $block['index'];
            $result[$bIdx] = [];

            foreach ($block['fields'] ?? [] as $bField) {
                $bSrcVal = trim((string)($bField['sourceValue'] ?? ''));
                if ($bSrcVal === '') {
                    continue;
                }

                $translatedBVal = $ai->translate($bSrcVal, $targetLang, $sourceLang, $provider);
                if ($translatedBVal !== null) {
                    $result[$bIdx][$bField['handle']] = $translatedBVal;
                }
            }

            foreach ($block['nestedMatrixFields'] ?? [] as $nestedMatrix) {
                $nestedTranslated = $this->aiTranslateBlocks(
                    $nestedMatrix['blocks'] ?? [],
                    $ai,
                    $targetLang,
                    $sourceLang,
                    $provider
                );
                if (!empty($nestedTranslated)) {
                    $result[$bIdx]['_nested'][$nestedMatrix['handle']] = $nestedTranslated;
                }
            }
        }

        return $result;
    }
}
