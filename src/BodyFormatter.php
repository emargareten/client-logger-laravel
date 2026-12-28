<?php

namespace Emargareten\ClientLogger;

use Illuminate\Support\Str;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Turns the body of a request or response into something worth logging.
 *
 * JSON and form data are masked. Text responses are logged if they have nothing
 * to hide, and anything else is described by its type and size.
 */
final readonly class BodyFormatter
{
    public function __construct(private Redactor $redactor, private ?int $textLimit = null) {}

    /**
     * @return array<array-key, mixed>|string
     */
    public function format(MessageInterface $message): array|string
    {
        $isResponse = $message instanceof ResponseInterface;
        $stream = $message->getBody();

        // Reading a stream that can't be rewound would leave nothing for the application.
        if (! $stream->isSeekable()) {
            return $isResponse ? 'Streamed Response' : 'Streamed Request';
        }

        $size = $stream->getSize();

        if ($size === 0) {
            return $isResponse ? 'Empty Response' : [];
        }

        // The header may be repeated, in which case its values are separated by commas.
        $type = strtolower(trim(Str::before(Str::before($message->getHeaderLine('Content-Type'), ';'), ',')));
        $isText = $isResponse && str_starts_with($type, 'text/');
        $description = sprintf('[%s, %s bytes]', $type ?: 'unknown type', $size ?? 'unknown');

        $mayHaveData = $isText
            || ($isResponse && $type === '')
            || Str::is(['*json*', 'application/x-www-form-urlencoded'], $type);

        // Anything else may be a large file.
        if (! $mayHaveData) {
            return $description;
        }

        try {
            $content = Str::chopStart((string) $stream, "\xEF\xBB\xBF");
        } finally {
            $stream->rewind();
        }

        $data = json_decode($content, true);

        // Some APIs send form data as text.
        if (! is_array($data) && $this->isForm($content)) {
            parse_str($content, $data);
        }

        return match (true) {
            is_array($data) => $this->redactor->data($data),
            $isText && $this->redactor->isSafe($content) => Str::limit($content, $this->textLimit ?? PHP_INT_MAX),
            default => $description,
        };
    }

    /**
     * Determine if the content has form fields. In anything else, a secret could be taken for the name of a field.
     */
    private function isForm(string $content): bool
    {
        return preg_match('~^[^=&]++=(?!=|\s*$)~', $content) === 1
            && preg_match('~(?:^|&)[\w.\~%+*:\[\]-]*+[^=&]~', $content) === 0;
    }
}
