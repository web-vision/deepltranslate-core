..  _bugfix-empty-language-list-is-not-cached-1796056312:

=========================================
Bugfix: Empty language list is not cached
=========================================


Description
===========

When the request for the supported languages failed once, for example
because of a network error, a timeout, an exceeded quota or a wrong API key,
:php-short:`\WebVision\Deepltranslate\Core\Service\DeeplService` got an
empty list and cached it for 24 hours. During that time every target
language counted as unsupported and editing a record failed with the
exception `The given language key "EN-GB" is not supported by DeepL` (code
1746959745) until the cache was flushed by hand.

Impact
======

An empty answer of DeepL is no longer cached, for the source and the target
languages alike. The next request asks DeepL again, so a short failure no
longer blocks the extension for a day. Filled lists are cached as before.
