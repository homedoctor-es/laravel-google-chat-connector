<?php

namespace GoogleChatConnector\Tests;

use DateTimeImmutable;
use GoogleChatConnector\GoogleChatLogHandler;
use GoogleChatConnector\LogNotification;
use Monolog\Logger;
use RuntimeException;

class LogNotificationTest extends TestCase
{
    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('app.name', 'Gadaca');
        $app['config']->set('app.env', 'production');
    }

    private function toArray(string $message, array $context): array
    {
        GoogleChatLogHandler::$additionalLogs = fn () => $context;
        $record = [
            'message' => $message,
            'context' => $context,
            'level' => Logger::ERROR,
            'level_name' => 'ERROR',
            'channel' => 'production',
            'datetime' => new DateTimeImmutable('2026-12-11 11:25:34'),
            'extra' => [],
        ];

        return (new LogNotification('general'))->toGoogleChat($record)->toArray();
    }

    private function widgetTexts(array $section): array
    {
        return array_map(
            static fn (array $widget) => $widget['decoratedText']['text'] ?? $widget['textParagraph']['text'],
            $section['widgets']
        );
    }

    public function test_it_sends_only_a_card_with_the_message_as_title()
    {
        $array = $this->toArray('Import run could not be recorded', ['error' => 'Deadlock', 'import_run' => 'a2ed']);

        $this->assertArrayNotHasKey('text', $array);
        $card = $array['cardsV2'][0]['card'];
        $this->assertSame('ERROR: Import run could not be recorded', $card['header']['title']);
        $this->assertSame('Gadaca · production', $card['header']['subtitle']);
        $this->assertCount(1, $card['sections']);

        $texts = $this->widgetTexts($card['sections'][0]);
        $this->assertStringStartsWith('2026-12-11 11:25:34', $texts[0]);
        $this->assertStringStartsWith('php ', $texts[1]);
        $this->assertSame('<b>Error:</b> Deadlock', $texts[2]);
        $this->assertSame('<b>Import Run:</b> a2ed', $texts[3]);
    }

    public function test_it_uses_the_exception_as_title_when_the_message_is_empty()
    {
        $exception = new RuntimeException('Citizen <117> not found', 0, new RuntimeException('SOAP fault'));
        $array = $this->toArray('', ['userId' => 117, 'exception' => $exception]);

        $card = $array['cardsV2'][0]['card'];
        $this->assertSame('ERROR: RuntimeException: Citizen <117> not found', $card['header']['title']);

        $texts = $this->widgetTexts($card['sections'][0]);
        // Relative to base_path(), which in Testbench is not this repo
        $this->assertStringEndsWith('tests/LogNotificationTest.php:' . $exception->getLine(), $texts[2]);
        $this->assertSame('<b>Previous:</b> RuntimeException: SOAP fault', $texts[3]);
        $this->assertSame('<b>UserId:</b> 117', $texts[4]);
        $this->assertCount(5, $texts);
        $this->assertStringNotContainsString('{}', implode(' ', $texts));

        $trace = $card['sections'][1];
        $this->assertSame('Stack trace', $trace['header']);
        $this->assertTrue($trace['collapsible']);
        $this->assertSame(0, $trace['uncollapsibleWidgetsCount']);
        $lines = explode('<br>', $this->widgetTexts($trace)[0]);
        $this->assertLessThanOrEqual(10, count($lines));
        $this->assertStringStartsWith('#0 ', $lines[0]);
    }

    public function test_it_keeps_the_message_as_title_and_shows_the_exception_in_the_details()
    {
        $exception = new RuntimeException('Odoo said no');
        $array = $this->toArray('Error confirming sale order', ['exception' => $exception]);

        $card = $array['cardsV2'][0]['card'];
        $this->assertSame('ERROR: Error confirming sale order', $card['header']['title']);
        $this->assertSame('RuntimeException: Odoo said no', $this->widgetTexts($card['sections'][0])[2]);
    }

    public function test_it_escapes_and_shortens_the_context_values()
    {
        $array = $this->toArray('Error', ['payload' => ['html' => '<b>' . str_repeat('x', 600) . '</b>']]);

        $text = $this->widgetTexts($array['cardsV2'][0]['card']['sections'][0])[2];
        $this->assertStringStartsWith('<b>Payload:</b> {&quot;html&quot;:&quot;&lt;b&gt;xxx', $text);
        $this->assertStringEndsWith('…', $text);
    }

    public function test_it_keeps_the_mentions_as_text()
    {
        config()->set('logging.channels.google-chat.notify_users.error', 'all');

        $array = $this->toArray('Error', []);

        $this->assertSame('<users/all>', $array['text']);
    }
}
