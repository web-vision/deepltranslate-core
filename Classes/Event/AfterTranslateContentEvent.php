<?php

declare(strict_types=1);

namespace WebVision\Deepltranslate\Core\Event;

use WebVision\Deepltranslate\Core\Domain\Dto\TranslateContext;

/**
 * Dipatched directly after content was fetched from API and the default processing was done.
 */
final class AfterTranslateContentEvent
{
    public function __construct(
        public string $content,
        public readonly TranslateContext $translateContext,
    ) {}
}
