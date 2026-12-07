<?php

declare(strict_types=1);

namespace WebVision\Deepltranslate\Core;

use DeepL\TextResult;
use WebVision\Deepltranslate\Core\Exception\ApiKeyNotSetException;

/**
 * A translator sending the DeepL style rule list of a translation to DeepL, see
 * https://developers.deepl.com/docs/api-reference/translate.
 *
 * {@see \WebVision\Deepltranslate\Core\Service\DeeplService} passes the style ID only to a translator implementing
 * this interface, so implementations of {@see ContextAwareTranslatorInterface} and {@see TranslatorInterface}
 * written before it keep working without one.
 */
interface StyleAwareTranslatorInterface extends ContextAwareTranslatorInterface
{
    /**
     * Dispatches a translation request towards the api.
     *
     * `$context` is text describing the content, which DeepL reads but does not translate, empty for none.
     * `$styleId` is the ID of a DeepL style rule list, empty for none.
     *
     * @return TextResult|TextResult[]|null
     *
     * @throws ApiKeyNotSetException
     */
    public function translate(
        string $content,
        ?string $sourceLang,
        string $targetLang,
        string $glossary = '',
        string $formality = '',
        string $context = '',
        string $styleId = '',
    ): array|TextResult|null;
}
