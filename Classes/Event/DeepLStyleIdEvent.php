<?php

declare(strict_types=1);

namespace WebVision\Deepltranslate\Core\Event;

use WebVision\Deepltranslate\Core\Domain\Dto\CurrentPage;

/**
 * Dispatched right before a field is sent to DeepL, to set the DeepL style rule list of the request.
 *
 * `$styleId` holds the ID of the style rule list the request would be sent with: the one set by the caller of
 * {@see \WebVision\Deepltranslate\Core\Service\DeeplService::translateContent()}, empty if none. An empty string sends
 * the request without a style rule list. The ID is taken "AS IS", it is not checked against the style rule lists of
 * the DeepL account, and DeepL decides which target languages accept it.
 *
 * `$sourceLanguage` is null when DeepL detects the source language. `$currentPage` is the page of the translated
 * record, null if it has none. Like {@see DeepLContextEvent}, it is never the page of a record translated before in
 * the same request.
 */
final class DeepLStyleIdEvent
{
    public function __construct(
        public string $styleId,
        public readonly ?string $sourceLanguage,
        public readonly string $targetLanguage,
        public readonly ?CurrentPage $currentPage,
    ) {}
}
