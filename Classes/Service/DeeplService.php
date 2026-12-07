<?php

declare(strict_types=1);

namespace WebVision\Deepltranslate\Core\Service;

use DeepL\Language;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use WebVision\Deepltranslate\Core\ContextAwareTranslatorInterface;
use WebVision\Deepltranslate\Core\Domain\Dto\TranslateContext;
use WebVision\Deepltranslate\Core\Domain\Dto\TranslatedTextResult;
use WebVision\Deepltranslate\Core\Domain\Enum\ContentFormat;
use WebVision\Deepltranslate\Core\Event\DeepLContextEvent;
use WebVision\Deepltranslate\Core\Event\DeepLGlossaryIdEvent;
use WebVision\Deepltranslate\Core\Event\DeepLStyleIdEvent;
use WebVision\Deepltranslate\Core\Exception\ApiKeyNotSetException;
use WebVision\Deepltranslate\Core\StyleAwareTranslatorInterface;
use WebVision\Deepltranslate\Core\TranslatorInterface;
use WebVision\Deepltranslate\Core\Utility\DeeplBackendUtility;

/**
 * Main entry point for connecting TYPO3 backend to the DeepL API
 */
#[Autoconfigure(public: true)]
final class DeeplService
{
    public function __construct(
        #[Autowire(service: 'cache.deepltranslateCore')]
        private readonly FrontendInterface $cache,
        private readonly TranslatorInterface $client,
        private readonly ProcessingInstruction $processingInstruction,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly LoggerInterface $logger,
        private readonly DeepLContextResolver $contextResolver,
        private readonly PlainTextDetector $plainTextDetector,
    ) {}

    /**
     * DeepL Api Call and format text to use in TYPO3
     * This function does not support formality languages please use DeeplService::translateContent()
     *
     * @deprecated Please use this function @see DeeplService::translateContent()
     */
    public function translateRequest(
        string $content,
        string $targetLanguage,
        string $sourceLanguage
    ): string {
        $translateContext = new TranslateContext($content);
        $translateContext->setSourceLanguageCode($sourceLanguage);
        $translateContext->setTargetLanguageCode($targetLanguage);

        return $this->translateContent($translateContext);
    }

    /**
     * Deepl Api Call and formart text to use in TYPO3
     */
    public function translateContent(TranslateContext $translateContext): string
    {
        if ($this->processingInstruction->isDeeplMode() === false) {
            $this->logger->warning('DeepL mode not set. Exit.');
            return $translateContext->getContent();
        }
        $contentFormat = $this->resolveContentFormat($translateContext);
        if ($contentFormat === ContentFormat::Code) {
            return $translateContext->getContent();
        }
        // If the source language is set to Autodetect, no glossary can be detected.
        if ($translateContext->getSourceLanguageCode() !== null) {
            /** @var DeepLGlossaryIdEvent $glossaryEvent */
            $glossaryEvent = $this->eventDispatcher->dispatch(new DeepLGlossaryIdEvent(
                $translateContext->getSourceLanguageCode(),
                $translateContext->getTargetLanguageCode(),
                DeeplBackendUtility::detectCurrentPage($this->processingInstruction)
            ));
            $glossaryId = $glossaryEvent->glossaryId;
            if ($glossaryId !== '') {
                $translateContext->setGlossaryId($glossaryId);
            }
        }
        // The page of this record only. A record without a page, like the metadata of a file, gets no context.
        $currentPage = DeeplBackendUtility::findCurrentPage($this->processingInstruction);
        $context = $translateContext->getContext();
        if (trim($context) === '' && $currentPage !== null) {
            $context = $this->contextResolver->resolve($currentPage->uid);
        }
        /** @var DeepLContextEvent $contextEvent */
        $contextEvent = $this->eventDispatcher->dispatch(new DeepLContextEvent(
            $context,
            $translateContext->getSourceLanguageCode(),
            $translateContext->getTargetLanguageCode(),
            $currentPage
        ));
        $translateContext->setContext(trim($contextEvent->context));
        /** @var DeepLStyleIdEvent $styleIdEvent */
        $styleIdEvent = $this->eventDispatcher->dispatch(new DeepLStyleIdEvent(
            $translateContext->getStyleId(),
            $translateContext->getSourceLanguageCode(),
            $translateContext->getTargetLanguageCode(),
            $currentPage
        ));
        $translateContext->setStyleId(trim($styleIdEvent->styleId));

        try {
            $preparedContent = $this->prepareContent($translateContext->getContent(), $contentFormat);
            // A translator implementing only TranslatorInterface, written before the context existed, gets none.
            // The same goes for the style ID and a translator not implementing StyleAwareTranslatorInterface.
            if ($this->client instanceof StyleAwareTranslatorInterface) {
                $response = $this->client->translate(
                    $preparedContent,
                    $translateContext->getSourceLanguageCode(),
                    $translateContext->getTargetLanguageCode(),
                    $translateContext->getGlossaryId(),
                    $translateContext->getFormality(),
                    $translateContext->getContext(),
                    $translateContext->getStyleId(),
                );
            } elseif ($this->client instanceof ContextAwareTranslatorInterface) {
                $response = $this->client->translate(
                    $preparedContent,
                    $translateContext->getSourceLanguageCode(),
                    $translateContext->getTargetLanguageCode(),
                    $translateContext->getGlossaryId(),
                    $translateContext->getFormality(),
                    $translateContext->getContext(),
                );
            } else {
                $response = $this->client->translate(
                    $preparedContent,
                    $translateContext->getSourceLanguageCode(),
                    $translateContext->getTargetLanguageCode(),
                    $translateContext->getGlossaryId(),
                    $translateContext->getFormality()
                );
            }
        } catch (ApiKeyNotSetException $exception) {
            // @todo Add proper error logging here.
            return $translateContext->getContent();
        }

        if ($response === null) {
            $this->logger->warning('Translation not successful');

            return '';
        }

        if (is_array($response)) {
            $content = '';
            foreach ($response as $result) {
                $content .= $result->text;
            }
        } else {
            $content = $response->text;
        }
        $lostLinks = [];
        foreach (is_array($response) ? $response : [$response] as $result) {
            if ($result instanceof TranslatedTextResult) {
                $lostLinks = [...$lostLinks, ...$result->lostLinks];
            }
        }
        $translateContext->setLostLinks($lostLinks);

        return $this->restoreContent($content, $contentFormat);
    }

    /**
     * Content of unknown format is plain text without a tag, with a processing instruction but no element, or when
     * the HTML parser would change it, for example "Fish & Chips", "Hello <?php echo 1; ?>" or "Ref <title> & co",
     * and rich text otherwise. Decoding rich text would break it, see
     * {@see self::restoreContent()}.
     */
    private function resolveContentFormat(TranslateContext $translateContext): ContentFormat
    {
        $contentFormat = $translateContext->getContentFormat();
        if ($contentFormat !== ContentFormat::Unknown) {
            return $contentFormat;
        }
        return $this->plainTextDetector->isPlainText($translateContext->getContent())
            ? ContentFormat::PlainText
            : ContentFormat::RichText;
    }

    /**
     * The translator handles its input as HTML, so plain text is escaped to keep "<" and "&" literal.
     */
    private function prepareContent(string $content, ContentFormat $contentFormat): string
    {
        if ($contentFormat === ContentFormat::PlainText) {
            return htmlspecialchars($content, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        }
        return $content;
    }

    /**
     * Rich text is returned as the HTML the translator serialized, which is the form the rich text editor
     * stores. Decoding it would turn an escaped "&lt;" into markup and break quotes inside attributes.
     *
     * Plain text is decoded, it was escaped before. `html_entity_decode()` instead of `htmlspecialchars_decode()`
     * decodes `&nbsp;` as well, which the HTML serializer writes for every non-breaking space, and it decodes in one
     * pass, so a text "&amp;nbsp;" becomes "&nbsp;" and not the character.
     */
    private function restoreContent(string $translatedContent, ContentFormat $contentFormat): string
    {
        return match ($contentFormat) {
            ContentFormat::PlainText => html_entity_decode($translatedContent, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'),
            ContentFormat::RichText, ContentFormat::Code, ContentFormat::Unknown => $translatedContent,
        };
    }

    /**
     * ToDo: Maybe rename the function to "findSupportedTargetLanguage".
     */
    public function detectTargetLanguage(string $languageCode): ?Language
    {
        return $this->findSupportedLanguages(
            $this->getSupportLanguage()['target'],
            $languageCode
        );
    }

    public function isTargetLanguageSupported(string $languageCode): bool
    {
        $supportedTargetLanguage = $this->getSupportLanguage()['target'];
        $language = $this->findSupportedLanguages($supportedTargetLanguage, $languageCode);
        return $language !== null;
    }

    /**
     * ToDo: Maybe rename the function to "findSupportedSourceLanguage".
     */
    public function detectSourceLanguage(string $languageCode): ?Language
    {
        return $this->findSupportedLanguages(
            $this->getSupportLanguage()['source'],
            $languageCode
        );
    }

    public function isSourceLanguageSupported(string $languageCode): bool
    {
        $supportedTargetLanguage = $this->getSupportLanguage()['source'];
        $language = $this->findSupportedLanguages($supportedTargetLanguage, $languageCode);
        return $language !== null;
    }

    /**
     * @param Language[] $langauges
     *
     * @return Language|null
     */
    private function findSupportedLanguages(array $langauges, string $languageCode): ?Language
    {
        foreach ($langauges as $supportedLanguage) {
            if ($supportedLanguage->code === $languageCode) {
                return $supportedLanguage;
            }
        }

        return null;
    }

    public function hasLanguageFormalitySupport(string $languageCode): bool
    {
        $languages = array_filter(
            $this->getSupportLanguage()['target'],
            function (Language $targetLanguage) use ($languageCode) {
                return $targetLanguage->code === $languageCode;
            }
        );
        /** @var Language $language */
        $language = array_shift($languages);

        return $language->supportsFormality !== null ? $language->supportsFormality : false;
    }

    /**
     * Default supported languages
     *
     * @see https://www.deepl.com/de/docs-api/translating-text/#request
     * @return array{source: Language[], target: Language[]}
     */
    public function getSupportLanguage(): array
    {
        return $this->loadSupportedLanguages();
    }

    /**
     * ToDo: Build own deepl language support object
     *
     * @return array{source: Language[], target: Language[]}
     */
    private function loadSupportedLanguages(): array
    {
        $apiSupportedLanguages = [
            'source' => [],
            'target' => [],
        ];

        $cacheIdentifier = 'wv-deepl-supported-languages-target';
        if (($supportedTargetLanguages = $this->cache->get($cacheIdentifier)) === false) {
            $supportedTargetLanguages = $this->loadSupportedLanguagesFromAPI();
            $this->cacheSupportedLanguages($cacheIdentifier, $supportedTargetLanguages);
        }

        $apiSupportedLanguages['target'] = $supportedTargetLanguages;

        $cacheIdentifier = 'wv-deepl-supported-languages-source';

        if (($supportedSourceLanguages = $this->cache->get($cacheIdentifier)) === false) {
            $supportedSourceLanguages = $this->loadSupportedLanguagesFromAPI('source');
            $this->cacheSupportedLanguages($cacheIdentifier, $supportedSourceLanguages);
        }

        $apiSupportedLanguages['source'] = $supportedSourceLanguages;

        return $apiSupportedLanguages;
    }

    /**
     * An empty answer means the request to DeepL failed (network, timeout, quota, API key), as DeepL always
     * supports languages. Caching it would block every translation for a day, so the next call asks again.
     *
     * @param Language[] $languages
     */
    private function cacheSupportedLanguages(string $cacheIdentifier, array $languages): void
    {
        if ($languages === []) {
            return;
        }

        $this->cache->set($cacheIdentifier, $languages, [], 86400);
    }

    /**
     * @return Language[]
     */
    private function loadSupportedLanguagesFromAPI(string $type = 'target'): array
    {
        try {
            return $this->client->getSupportedLanguageByType($type);
        } catch (ApiKeyNotSetException $exception) {
            $this->logger->error(sprintf('%s (%d)', $exception->getMessage(), $exception->getCode()));
            return [];
        }
    }
}
