<?php

namespace GoogleChatConnector;

use Exception;
use GoogleChatConnector\Enums\Icon;
use GoogleChatConnector\Widgets\DecoratedText;
use GoogleChatConnector\Widgets\Icons\KnownIcon;
use GoogleChatConnector\Widgets\TextParagraph;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Notifications\Notification;
use JsonSerializable;
use Monolog\Logger;
use ReflectionClass;
use Throwable;

/**
 * Log record sent as one card: the level and the message (or the exception) as header, the details below and the
 * first lines of the stack trace in a collapsed section. The full record stays in the other log channels.
 */
class LogNotification extends Notification
{
    /**
     * Characters of the card title and of each context value
     */
    protected const TITLE_LENGTH = 200;
    protected const VALUE_LENGTH = 500;

    /**
     * Stack trace lines shown in the card
     */
    protected const TRACE_LINES = 10;

    public function via($notifiable)
    {
        return [GoogleChatChannel::class];
    }

    public function toGoogleChat($record)
    {
        return $this->getRequestBody($record)->to($this->space);
    }

    /**
     * Get the request body content.
     *
     * @param array $record
     * @return GoogleChatMessage
     * @throws Exception
     */
    protected function getRequestBody(array $record): GoogleChatMessage
    {
        $exception = $this->getException($record['context'] ?? []);

        $sections = [
            Section::create($this->getDetailWidgets($record, $exception))->header('Details'),
        ];
        if ($exception !== null) {
            $sections[] = Section::create($this->getTraceWidget($exception))
                ->header('Stack trace')
                ->setCollapsible(true)
                ->setUncollapsibleWidgetsCount(0);
        }

        $message = GoogleChatMessage::create();
        // Text only to mention users: the card has the rest
        $mentions = trim($this->getNotifiableText($record['level'] ?? ''));
        if ($mentions !== '') {
            $message->text($mentions);
        }

        return $message->cardV2([
            CardV2::create('info-card-id', $sections)->header(
                $this->getTitle($record, $exception),
                $this->getSubtitle()
            ),
        ]);
    }

    /**
     * Level and message; the exception when the message is empty or is the exception message
     */
    protected function getTitle(array $record, ?Throwable $exception): string
    {
        $message = trim($record['message'] ?? '');
        if ($exception !== null && !$this->isOwnMessage($message, $exception)) {
            $message = $this->describeException($exception);
        }

        return $this->limit("{$record['level_name']}: {$message}", self::TITLE_LENGTH);
    }

    protected function getSubtitle(): string
    {
        $parts = [];
        if (config('app.name')) {
            $parts[] = config('app.name');
        }
        $env = config('app.env');
        if (!$env) {
            $env = 'NA';
        }
        $parts[] = $env;

        return implode(' · ', $parts);
    }

    /**
     * @return DecoratedText[]
     */
    protected function getDetailWidgets(array $record, ?Throwable $exception): array
    {
        $widgets = [
            $this->cardWidget($record['datetime']->format('Y-m-d H:i:s T'), Icon::CLOCK),
            $this->cardWidget($this->escape($this->getOrigin()), Icon::BUS),
        ];

        if ($exception !== null) {
            if ($this->isOwnMessage(trim($record['message'] ?? ''), $exception)) {
                // The title has the log message: show the exception here
                $widgets[] = $this->cardWidget(
                    $this->escape($this->limit($this->describeException($exception), self::VALUE_LENGTH)),
                    Icon::DESCRIPTION
                );
            }
            $widgets[] = $this->cardWidget(
                $this->escape($this->relativePath($exception->getFile()) . ':' . $exception->getLine()),
                Icon::MAP_PIN
            );
            if ($exception->getPrevious() !== null) {
                $previous = $this->limit($this->describeException($exception->getPrevious()), self::VALUE_LENGTH);
                $widgets[] = $this->cardWidget('<b>Previous:</b> ' . $this->escape($previous), Icon::DESCRIPTION);
            }
        }

        return [...$widgets, ...$this->getCustomLogs()];
    }

    protected function getTraceWidget(Throwable $exception): TextParagraph
    {
        $lines = array_slice(explode("\n", $exception->getTraceAsString()), 0, self::TRACE_LINES);
        $lines = array_map(fn (string $line) => $this->escape($this->relativePath($line)), $lines);

        return TextParagraph::create(implode('<br>', $lines));
    }

    /**
     * A log message of its own, not empty nor the message of the exception
     */
    protected function isOwnMessage(string $message, Throwable $exception): bool
    {
        return $message !== '' && $message !== trim($exception->getMessage());
    }

    /**
     * Command for the console, method and URL (without query string) for a request
     */
    protected function getOrigin(): string
    {
        if (app()->runningInConsole()) {
            return trim('php ' . implode(' ', $_SERVER['argv'] ?? []));
        }

        return request()->method() . ' ' . request()->url();
    }

    /**
     * The exception of the context: the 'exception' key, as Laravel reports them, or else the first one found
     */
    protected function getException(array $context): ?Throwable
    {
        if (($context['exception'] ?? null) instanceof Throwable) {
            return $context['exception'];
        }
        foreach ($context as $value) {
            if ($value instanceof Throwable) {
                return $value;
            }
        }

        return null;
    }

    protected function describeException(Throwable $exception): string
    {
        $class = (new ReflectionClass($exception))->getShortName();
        $message = trim($exception->getMessage());
        if ($message === '') {
            return $class;
        }

        return "{$class}: {$message}";
    }

    protected function getNotifiableText($level): string
    {
        $levelBasedUserIds = [
            Logger::EMERGENCY => config('logging.channels.google-chat.notify_users.emergency'),
            Logger::ALERT => config('logging.channels.google-chat.notify_users.alert'),
            Logger::CRITICAL => config('logging.channels.google-chat.notify_users.critical'),
            Logger::ERROR => config('logging.channels.google-chat.notify_users.error'),
            Logger::WARNING => config('logging.channels.google-chat.notify_users.warning'),
            Logger::NOTICE => config('logging.channels.google-chat.notify_users.notice'),
            Logger::INFO => config('logging.channels.google-chat.notify_users.info'),
            Logger::DEBUG => config('logging.channels.google-chat.notify_users.debug'),
        ][$level] ?? '';

        $levelBasedUserIds = trim($levelBasedUserIds);
        if (($userIds = config('logging.channels.google-chat.notify_users.default')) && $levelBasedUserIds) {
            $levelBasedUserIds = ",$levelBasedUserIds";
        }

        return $this->constructNotifiableText(trim($userIds) . $levelBasedUserIds);
    }


    /**
     * Card widget content.
     *
     * @param string $text
     * @param string $icon
     * @return DecoratedText
     */
    public function cardWidget(string $text, string $icon): DecoratedText
    {
        return DecoratedText::create($text)->startIcon(KnownIcon::create($icon));
    }

    /**
     * Get the notifiable text for the given userIds String.
     *
     * @param $userIds
     * @return string
     */
    protected function constructNotifiableText($userIds): string
    {
        if (!$userIds) {
            return '';
        }

        $allUsers = '';
        $otherIds = implode(array_map(function ($userId) use (&$allUsers) {
            if (strtolower($userId) === 'all') {
                $allUsers = '<users/all> ';
                return '';
            }

            return "<users/$userId> ";
        }, array_unique(
                explode(',', $userIds))
        ));

        return $allUsers . $otherIds;
    }


    /**
     * Get the card content.
     *
     * @param array $record
     * @return string
     */
    protected function getLevelContent(array $record): string
    {
        $color = [
            Logger::EMERGENCY => '#ff1100',
            Logger::ALERT => '#ff1100',
            Logger::CRITICAL => '#ff1100',
            Logger::ERROR => '#ff1100',
            Logger::WARNING => '#ffc400',
            Logger::NOTICE => '#00aeff',
            Logger::INFO => '#48d62f',
            Logger::DEBUG => '#000000',
        ][$record['level']] ?? '#ff1100';

        return "<font color='{$color}'>{$record['level_name']}</font>";
    }

    /**
     * One widget per context value. Exceptions are left out: they are shown apart.
     *
     * @return array
     * @throws Exception
     */
    public function getCustomLogs(): array
    {
        $additionalLogs = GoogleChatLogHandler::$additionalLogs;

        if (!$additionalLogs) {
            return [];
        }

        $additionalLogs = $additionalLogs(request());
        if ($additionalLogs === null) {
            return [];
        }
        if (!is_array($additionalLogs)) {
            throw new Exception('Data returned from the additional Log must be an array.');
        }

        $logs = [];
        foreach ($additionalLogs as $key => $value) {
            if ($value instanceof Throwable || $value === null || $value === '' || $value === []) {
                continue;
            }

            $value = $this->escape($this->limit($this->stringify($value), self::VALUE_LENGTH));
            if (!is_numeric($key)) {
                $key = $this->escape(ucwords(str_replace('_', ' ', $key)));
                $value = "<b>{$key}:</b> $value";
            }
            $logs[] = $this->cardWidget($value, Icon::CONFIRMATION_NUMBER_ICON);
        }

        return $logs;
    }

    protected function stringify(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_bool($value)) {
            return var_export($value, true);
        }
        if (is_scalar($value)) {
            return (string) $value;
        }
        if ($value instanceof Arrayable) {
            $value = $value->toArray();
        }
        if (is_array($value) || $value instanceof JsonSerializable) {
            $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
            if ($json !== false) {
                return $json;
            }
        }
        if (is_object($value) && method_exists($value, '__toString')) {
            return (string) $value;
        }

        return get_debug_type($value);
    }

    protected function relativePath(string $text): string
    {
        return str_replace(rtrim(base_path(), '/') . '/', '', $text);
    }

    protected function limit(string $text, int $length): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text));
        if (mb_strlen($text) <= $length) {
            return $text;
        }

        return mb_substr($text, 0, $length - 1) . '…';
    }

    /**
     * Card texts are HTML: escape the values so that they are shown as they are
     */
    protected function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
    }

    public function __construct(protected string $space)
    {
    }
}
