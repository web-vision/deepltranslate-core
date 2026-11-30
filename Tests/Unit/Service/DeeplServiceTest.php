<?php

declare(strict_types=1);

namespace WebVision\Deepltranslate\Core\Tests\Unit\Service;

use Closure;
use DeepL\Language;
use DeepL\TextResult;
use DeepL\Translator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\EventDispatcher\EventDispatcher;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use WebVision\Deepltranslate\Core\Client;
use WebVision\Deepltranslate\Core\ClientInterface;
use WebVision\Deepltranslate\Core\ConfigurationInterface;
use WebVision\Deepltranslate\Core\Domain\Dto\TranslateContext;
use WebVision\Deepltranslate\Core\Domain\Enum\ContentFormat;
use WebVision\Deepltranslate\Core\Service\DeeplService;
use WebVision\Deepltranslate\Core\Service\HtmlXmlConverter;
use WebVision\Deepltranslate\Core\Service\LostLink;
use WebVision\Deepltranslate\Core\Service\ProcessingInstruction;

#[CoversClass(DeeplService::class)]
final class DeeplServiceTest extends UnitTestCase
{
    public static function translateContentDataProvider(): \Generator
    {
        yield 'rich text keeps escaped markup in text' => [
            'contentFormat' => ContentFormat::RichText,
            'content' => '<p>Nutze &lt;b&gt; für fett &amp; mehr</p>',
            'expectedSent' => '<p>Nutze &lt;b&gt; für fett &amp; mehr</p>',
            'expected' => '<p>Nutze &lt;b&gt; für fett &amp; mehr</p>',
        ];
        yield 'rich text keeps quotes inside attributes escaped' => [
            'contentFormat' => ContentFormat::RichText,
            'content' => '<p><a href="t3://page?uid=1&amp;x=2" title="Mehr &quot;erfahren&quot;">Link</a> und&nbsp;mehr</p>',
            // The title is sent as a text of its own, see Client::translate().
            'expectedSent' => [
                "<p><a href=\"t3://page?uid=1&amp;x=2\" title=\"Mehr &quot;erfahren&quot;\" dlt-r=\"0\">Link</a> und\u{00A0}mehr</p>",
                'Mehr "erfahren"',
            ],
            'expected' => '<p><a href="t3://page?uid=1&amp;x=2" title="Mehr &quot;erfahren&quot;">Link</a> und&nbsp;mehr</p>',
        ];
        yield 'plain text with markup characters stays literal' => [
            'contentFormat' => ContentFormat::PlainText,
            'content' => 'Kinder < 12 & "Eltern" nutzen <b> für \'fett\'',
            'expectedSent' => 'Kinder &lt; 12 &amp; "Eltern" nutzen &lt;b&gt; für \'fett\'',
            'expected' => 'Kinder < 12 & "Eltern" nutzen <b> für \'fett\'',
        ];
        yield 'plain text with entity-like text and non-breaking space stays literal' => [
            'contentFormat' => ContentFormat::PlainText,
            'content' => "Tom &amp; Jerry\u{00A0}GmbH &nbsp;",
            'expectedSent' => "Tom &amp;amp; Jerry\u{00A0}GmbH &amp;nbsp;",
            'expected' => "Tom &amp; Jerry\u{00A0}GmbH &nbsp;",
        ];
        yield 'content of unknown format with markup is rich text' => [
            'contentFormat' => ContentFormat::Unknown,
            'content' => 'Preise &amp; Leistungen <b>fett</b>',
            'expectedSent' => 'Preise &amp; Leistungen <b dlt-r="0">fett</b>',
            'expected' => 'Preise &amp; Leistungen <b>fett</b>',
        ];
        yield 'content of unknown format with markup keeps entities and non-breaking spaces' => [
            'contentFormat' => ContentFormat::Unknown,
            'content' => '<p>a&nbsp;b &lt;c&gt;</p>',
            'expectedSent' => "<p>a\u{00A0}b &lt;c&gt;</p>",
            'expected' => '<p>a&nbsp;b &lt;c&gt;</p>',
        ];
        // deepltranslate-core#692: the markup of the report, as an add-on without a content format sends it.
        yield 'content of unknown format with markup keeps quotes in attributes and escaped markup' => [
            'contentFormat' => ContentFormat::Unknown,
            'content' => '<p><a href="t3://page?uid=1" title="Unser &quot;Angebot&quot; anfragen">Angebot</a> – a &lt;b&gt; tag</p>',
            'expectedSent' => [
                '<p><a href="t3://page?uid=1" title="Unser &quot;Angebot&quot; anfragen" dlt-r="0">Angebot</a> – a &lt;b&gt; tag</p>',
                'Unser "Angebot" anfragen',
            ],
            'expected' => '<p><a href="t3://page?uid=1" title="Unser &quot;Angebot&quot; anfragen">Angebot</a> – a &lt;b&gt; tag</p>',
        ];
        // A plain text field holding markup the HTML parser keeps cannot be told from rich text. Callers that know
        // the field set its content format.
        yield 'content of unknown format with markup the HTML parser keeps is returned as rich text' => [
            'contentFormat' => ContentFormat::Unknown,
            'content' => 'Preise & Leistungen <b>fett</b>',
            'expectedSent' => 'Preise &amp; Leistungen <b dlt-r="0">fett</b>',
            'expected' => 'Preise &amp; Leistungen <b>fett</b>',
        ];
        yield 'content of unknown format with an ampersand the HTML parser keeps is rich text' => [
            'contentFormat' => ContentFormat::Unknown,
            'content' => '<p>Q&A with <b>AT&T</b></p>',
            'expectedSent' => '<p>Q&amp;A with <b dlt-r="0">AT&amp;T</b></p>',
            'expected' => '<p>Q&amp;A with <b>AT&amp;T</b></p>',
        ];
        yield 'content of unknown format without tags is plain text' => [
            'contentFormat' => ContentFormat::Unknown,
            'content' => 'Fish &amp; Chips for kids < 12 & "parents"',
            'expectedSent' => 'Fish &amp;amp; Chips for kids &lt; 12 &amp; "parents"',
            'expected' => 'Fish &amp; Chips for kids < 12 & "parents"',
        ];
        yield 'content of unknown format without tags keeps entity-like text' => [
            'contentFormat' => ContentFormat::Unknown,
            'content' => "Tom &amp; Jerry\u{00A0}GmbH &nbsp;",
            'expectedSent' => "Tom &amp;amp; Jerry\u{00A0}GmbH &amp;nbsp;",
            'expected' => "Tom &amp; Jerry\u{00A0}GmbH &nbsp;",
        ];
        yield 'content of unknown format with a lone non-breaking space' => [
            'contentFormat' => ContentFormat::Unknown,
            'content' => "\u{00A0}",
            'expectedSent' => "\u{00A0}",
            'expected' => "\u{00A0}",
        ];
        yield 'content of unknown format the HTML parser would change is plain text' => [
            'contentFormat' => ContentFormat::Unknown,
            'content' => 'Ref <title> & co',
            'expectedSent' => 'Ref &lt;title&gt; &amp; co',
            'expected' => 'Ref <title> & co',
        ];
        // DPL-268: the HTML parser keeps a processing instruction, a browser reads it as a comment.
        yield 'content of unknown format with a processing instruction is plain text' => [
            'contentFormat' => ContentFormat::Unknown,
            'content' => 'Hello <?php echo 1; ?> & "you"',
            'expectedSent' => 'Hello &lt;?php echo 1; ?&gt; &amp; "you"',
            'expected' => 'Hello <?php echo 1; ?> & "you"',
        ];
        yield 'content of unknown format with markup and a processing instruction is rich text' => [
            'contentFormat' => ContentFormat::Unknown,
            'content' => '<?xml version="1.0"?><svg><title>Logo</title></svg>',
            'expectedSent' => '<dlt-i dlt-n="0"/><svg><title>Logo</title></svg>',
            'expected' => '<?xml version="1.0"?><svg><title>Logo</title></svg>',
        ];
        yield 'rich text keeps a processing instruction' => [
            'contentFormat' => ContentFormat::RichText,
            'content' => '<p>Hello <?php echo 1; ?> world</p>',
            'expectedSent' => '<p>Hello <dlt-i dlt-n="0"/> world</p>',
            'expected' => '<p>Hello <?php echo 1; ?> world</p>',
        ];
        yield 'content of unknown format with a broken end tag is plain text' => [
            'contentFormat' => ContentFormat::Unknown,
            'content' => 'I </3 you & "me"',
            'expectedSent' => 'I &lt;/3 you &amp; "me"',
            'expected' => 'I </3 you & "me"',
        ];
        yield 'code is not sent' => [
            'contentFormat' => ContentFormat::Code,
            'content' => '<script>var label = "Opening hours"; if (a < b) {}</script>',
            'expectedSent' => null,
            'expected' => '<script>var label = "Opening hours"; if (a < b) {}</script>',
        ];
    }

    /**
     * DeepL is replaced by a client returning its input, so the test covers everything the
     * extension does to the content before and after the API call.
     *
     * @param string|list<string>|null $expectedSent the texts sent to DeepL, `null` for none
     */
    #[Test]
    #[DataProvider('translateContentDataProvider')]
    public function translateContentReturnsContentInTheFormatOfTheField(
        ContentFormat $contentFormat,
        string $content,
        string|array|null $expectedSent,
        string $expected,
    ): void {
        $sent = [];
        $translator = $this->createMock(Translator::class);
        $translator->expects($expectedSent === null ? static::never() : static::once())->method('translateText')->willReturnCallback(
            static function (string|array $text) use (&$sent): TextResult|array {
                $texts = (array)$text;
                $sent = [...$sent, ...$texts];
                $results = array_map(static fn (string $text): TextResult => new TextResult($text, 'DE', mb_strlen($text)), $texts);
                return is_array($text) ? $results : $results[0];
            }
        );
        $client = new Client($this->createMock(ConfigurationInterface::class), new HtmlXmlConverter());
        $client->setLogger(new NullLogger());
        Closure::bind(
            function (Translator $translator): void {
                $this->translator = $translator;
            },
            $client,
            Client::class
        )->call($client, $translator);
        $runtimeCache = $this->createMock(FrontendInterface::class);
        $runtimeCache->method('has')->willReturn(true);
        $runtimeCache->method('get')->willReturn([
            'tableName' => null,
            'id' => null,
            'deeplMode' => true,
        ]);
        $subject = new DeeplService(
            $this->createMock(FrontendInterface::class),
            $client,
            new ProcessingInstruction($runtimeCache),
            $this->createMock(EventDispatcher::class),
        );
        $subject->setLogger(new NullLogger());
        $translateContext = new TranslateContext($content);
        $translateContext->setSourceLanguageCode('auto');
        $translateContext->setTargetLanguageCode('EN-GB');
        $translateContext->setContentFormat($contentFormat);

        static::assertSame($expected, $subject->translateContent($translateContext));
        static::assertSame((array)$expectedSent, $sent);
    }

    #[Test]
    public function translateContentHandsTheLostLinksToTheContext(): void
    {
        $translator = $this->createMock(Translator::class);
        $translator->method('translateText')->willReturn(
            new TextResult('<p>This is the <em dlt-r="0">extended</em> warranty for your bicycle.</p>', 'DE', 51)
        );
        $client = new Client($this->createMock(ConfigurationInterface::class), new HtmlXmlConverter());
        $client->setLogger(new NullLogger());
        Closure::bind(
            function (Translator $translator): void {
                $this->translator = $translator;
            },
            $client,
            Client::class
        )->call($client, $translator);
        $runtimeCache = $this->createMock(FrontendInterface::class);
        $runtimeCache->method('has')->willReturn(true);
        $runtimeCache->method('get')->willReturn(['tableName' => null, 'id' => null, 'deeplMode' => true]);
        $subject = new DeeplService(
            $this->createMock(FrontendInterface::class),
            $client,
            new ProcessingInstruction($runtimeCache),
            $this->createMock(EventDispatcher::class),
        );
        $subject->setLogger(new NullLogger());
        $translateContext = new TranslateContext('<p>Das ist die Garantie<em>verlängerung</em> für Ihr Fahr<a href="t3://page?uid=5">rad</a>.</p>');
        $translateContext->setSourceLanguageCode('auto');
        $translateContext->setTargetLanguageCode('EN-GB');
        $translateContext->setContentFormat(ContentFormat::RichText);

        static::assertSame('<p>This is the <em>extended</em> warranty for your bicycle.</p>', $subject->translateContent($translateContext));
        static::assertEquals([new LostLink('t3://page?uid=5', 'rad')], $translateContext->getLostLinks());
    }

    #[Test]
    public function translateContextDefaultsToUnknownContentFormat(): void
    {
        static::assertSame(ContentFormat::Unknown, (new TranslateContext('Text'))->getContentFormat());
    }

    #[Test]
    public function getSupportLanguageDoesNotCacheAnEmptyAnswer(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('getSupportedLanguageByType')->willReturn([]);
        $cache = $this->createMock(FrontendInterface::class);
        $cache->method('get')->willReturn(false);
        $cache->expects(static::never())->method('set');
        $subject = new DeeplService(
            $cache,
            $client,
            new ProcessingInstruction($this->createMock(FrontendInterface::class)),
            $this->createMock(EventDispatcher::class),
        );
        $subject->setLogger(new NullLogger());

        static::assertSame(['source' => [], 'target' => []], $subject->getSupportLanguage());
    }

    #[Test]
    public function getSupportLanguageCachesAFilledAnswer(): void
    {
        $language = new Language('English (British)', 'EN-GB', true);
        $client = $this->createMock(ClientInterface::class);
        $client->method('getSupportedLanguageByType')->willReturn([$language]);
        $cache = $this->createMock(FrontendInterface::class);
        $cache->method('get')->willReturn(false);
        $cache->expects(static::exactly(2))->method('set')->with(static::anything(), [$language], [], 86400);
        $subject = new DeeplService(
            $cache,
            $client,
            new ProcessingInstruction($this->createMock(FrontendInterface::class)),
            $this->createMock(EventDispatcher::class),
        );
        $subject->setLogger(new NullLogger());

        static::assertSame(['source' => [$language], 'target' => [$language]], $subject->getSupportLanguage());
    }
}
