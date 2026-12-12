<?php

declare(strict_types=1);

namespace thekitchenagency\translations\models;

use Craft;
use craft\base\Model;
use craft\helpers\App;

/**
 * Settings model for TKA Translations.
 */
class Settings extends Model
{
    public string $pluginName = 'TKA Versio';
    public string $sourceLanguage = '';
    /** @var array|string|null */
    public array|string|null $categories = ['site'];
    public bool|string|int $compileToFiles = true;
    public string $compilationPath = '@translations';
    public bool|string|int $addMissingTranslations = false;
    public bool|string|int $addMissingSiteRequestOnly = true;
    /** @var array|string|null */
    public array|string|null $scanPaths = [];
    /** @var array|string|null */
    public array|string|null $excludedMessages = [];
    /** @var array|string|null */
    public array|string|null $translatableSections = []; // Empty means all multi-site sections

    // AI Translation Settings
    public string $defaultAiProvider = 'deepl'; // 'deepl', 'openai', 'gemini'
    public ?string $deeplApiKey = null;
    public string $deeplApiType = 'free'; // 'free', 'pro'
    public ?string $openaiApiKey = null;
    public string $openaiModel = 'gpt-4o-mini';
    public ?string $geminiApiKey = null;
    public string $geminiModel = 'gemini-flash-latest';

    public function init(): void
    {
        parent::init();
        $this->normalizeAttributes();
    }

    public function beforeValidate(): bool
    {
        $this->normalizeAttributes();
        return parent::beforeValidate();
    }

    private function normalizeAttributes(): void
    {
        foreach (['categories', 'scanPaths', 'excludedMessages', 'translatableSections'] as $attr) {
            if (!is_array($this->$attr)) {
                $this->$attr = [];
            }
        }

        if (empty($this->categories)) {
            $this->categories = ['site'];
        }

        $this->compileToFiles = (bool)$this->compileToFiles;
        $this->addMissingTranslations = (bool)$this->addMissingTranslations;
        $this->addMissingSiteRequestOnly = (bool)$this->addMissingSiteRequestOnly;
    }

    public function defineRules(): array
    {
        return [
            [['pluginName', 'sourceLanguage', 'compilationPath', 'defaultAiProvider', 'deeplApiKey', 'deeplApiType', 'openaiApiKey', 'openaiModel', 'geminiApiKey', 'geminiModel'], 'string'],
            [['categories', 'scanPaths', 'excludedMessages', 'translatableSections'], 'safe'],
            [['compileToFiles', 'addMissingTranslations', 'addMissingSiteRequestOnly'], 'boolean'],
            ['categories', 'default', 'value' => ['site']],
        ];
    }

    public function getSourceLanguage(): string
    {
        return $this->sourceLanguage ?: Craft::$app->getSites()->getPrimarySite()->language;
    }

    public function getCategories(): array
    {
        if (empty($this->categories)) {
            return ['site'];
        }

        $cats = [];
        foreach ($this->categories as $category) {
            if (is_array($category)) {
                $cats[] = (string)($category['category'] ?? $category['value'] ?? '');
            } elseif (is_string($category)) {
                $cats[] = $category;
            }
        }

        $cleaned = array_values(array_unique(array_filter(array_map('trim', $cats))));
        return !empty($cleaned) ? $cleaned : ['site'];
    }

    public function getScanPaths(): array
    {
        if (empty($this->scanPaths)) {
            return ['@templates'];
        }

        $paths = [];
        foreach ($this->scanPaths as $entry) {
            if (is_array($entry)) {
                $paths[] = (string)($entry['path'] ?? $entry['value'] ?? '');
            } elseif (is_string($entry)) {
                $paths[] = $entry;
            }
        }

        $cleaned = array_values(array_unique(array_filter(array_map('trim', $paths))));
        return !empty($cleaned) ? $cleaned : ['@templates'];
    }

    public function getExcludedMessages(): array
    {
        if (empty($this->excludedMessages)) {
            return [];
        }

        $patterns = [];
        foreach ($this->excludedMessages as $pattern) {
            if (is_array($pattern)) {
                $patterns[] = (string)($pattern['pattern'] ?? $pattern['value'] ?? '');
            } elseif (is_string($pattern)) {
                $patterns[] = $pattern;
            }
        }

        return array_values(array_unique(array_filter(array_map('trim', $patterns))));
    }

    public function getDeeplApiKey(): ?string
    {
        $key = App::parseEnv($this->deeplApiKey);
        return $key !== null ? trim($key) : null;
    }

    public function getOpenaiApiKey(): ?string
    {
        $key = App::parseEnv($this->openaiApiKey);
        return $key !== null ? trim($key) : null;
    }

    public function getGeminiApiKey(): ?string
    {
        $key = App::parseEnv($this->geminiApiKey);
        return $key !== null ? trim($key) : null;
    }

    public function hasAiTranslationConfigured(): bool
    {
        return !empty($this->getDeeplApiKey())
            || !empty($this->getOpenaiApiKey())
            || !empty($this->getGeminiApiKey());
    }
}
