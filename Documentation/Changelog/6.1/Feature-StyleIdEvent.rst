..  _feature-style-id-event-597:

===============================
Feature: Event for the style ID
===============================


Description
===========

DeepL translates with a `style rule list
<https://developers.deepl.com/docs/api-reference/style-rules>`__ when the
request carries its `style_id`. The extension sent none, the same way it
sends a glossary only through the event
:php-short:`\WebVision\Deepltranslate\Core\Event\DeepLGlossaryIdEvent`.

The PSR-14 event
:php-short:`\WebVision\Deepltranslate\Core\Event\DeepLStyleIdEvent` is
dispatched right before a field is sent to DeepL. Its property `styleId` holds
the ID of the style rule list the request is sent with and can be changed. An
empty string sends the request without a style rule list. The event carries the
source language (`null` when DeepL detects it), the target language and the
page of the translated record as
:php-short:`\WebVision\Deepltranslate\Core\Domain\Dto\CurrentPage` (`null`
without one).

..  code-block:: php
    :caption: EXT:my_extension/Classes/EventListener/ShopStyle.php

    use TYPO3\CMS\Core\Attribute\AsEventListener;
    use WebVision\Deepltranslate\Core\Event\DeepLStyleIdEvent;

    #[AsEventListener('my-extension/shop-style')]
    final readonly class ShopStyle
    {
        public function __invoke(DeepLStyleIdEvent $event): void
        {
            if ($event->targetLanguage === 'DE') {
                $event->styleId = 'dca2e053-8ae5-45e6-a0d2-881156e7f4e4';
            }
        }
    }

The ID is sent as it is, it is not checked against the style rule lists of the
DeepL account, and DeepL decides which target languages accept it. A caller of
:php:`DeeplService::translateContent()` sets a style ID with
:php:`TranslateContext::setStyleId()`, the event is dispatched with that ID.

Impact
======

Integrators can translate with a DeepL style rule list per language, page or
record. Without a listener, requests are sent as before.

The translator of the extension implements the new
:php:`\WebVision\Deepltranslate\Core\StyleAwareTranslatorInterface`, which
extends :php:`\WebVision\Deepltranslate\Core\ContextAwareTranslatorInterface`
by the argument :php:`string $styleId = ''` of :php:`translate()`. A custom
translator implementing only :php:`TranslatorInterface` or
:php:`ContextAwareTranslatorInterface` keeps working and is called without a
style ID, implement the new interface to receive it.

See issue `#597 <https://github.com/web-vision/deepltranslate-core/issues/597>`__.
