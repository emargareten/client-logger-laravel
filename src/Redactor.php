<?php

namespace Emargareten\ClientLogger;

/**
 * Masks the values of hidden names, which are compared ignoring case, dashes and underscores.
 */
final readonly class Redactor
{
    public const MASK = '********';

    /**
     * Matches a username and password, which may have characters that should have been encoded. A port is not a password.
     */
    private const CREDENTIALS = '(?!\*{8}@)(?:[^\s/?#"<>]+|[^\s/?#"<>:@\[]*+:(?!\d{0,5}+[/?#])[^\s"<>]{0,200})@';

    /** @var array<string, true> */
    private array $hidden;

    /**
     * Matches a hidden name with a value ("token=x", '"token":"x"' or "<token>x"), or a URI with credentials.
     */
    private string $pattern;

    /**
     * @param  array<int, string>  $names
     * @param  array<int, string>  $namesInText  More names to hide in text and URIs.
     */
    public function __construct(array $names, array $namesInText = [])
    {
        $this->hidden = $this->normalizeAll($names);

        $name = '(?<![\w-])[-_]*+(?:'.implode('|', array_map(
            fn (int|string $name) => implode('[-_. ]*', array_map(preg_quote(...), str_split((string) $name))),
            array_keys($this->hidden + $this->normalizeAll($namesInText)),
        ) ?: ['(?!)']).')';

        $this->pattern = '~'.$name.'(?:["\'\]\s]|\[\w*+\])*+[=:](?!\*{8})'
            .'|<(?:[\w.-]++:)?+'.$name.'[\s/>]'
            .'|//'.self::CREDENTIALS.'~i';
    }

    public function hides(string $name): bool
    {
        return isset($this->hidden[$this->normalize($name)]);
    }

    /**
     * Mask hidden keys at any depth.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public function data(array $data): array
    {
        foreach ($data as $key => $value) {
            $data[$key] = match (true) {
                $this->hides((string) $key) => self::MASK,
                is_array($value) => $this->data($value),
                is_string($value) => $this->text($value),
                default => $value,
            };
        }

        return $data;
    }

    /**
     * Describe text by its size if it has something to hide, as text can't be masked reliably.
     */
    public function text(string $text): string
    {
        return $this->isSafe($text) ? $text : '['.strlen($text).' bytes]';
    }

    public function isSafe(string $text): bool
    {
        // Text may be encoded in several ways, even more than once.
        for ($i = 0; $i < 3; $i++) {
            $text = html_entity_decode(urldecode($text));
        }

        return preg_match($this->pattern, str_replace(["\0", '\\'], '', $text)) === 0;
    }

    /**
     * Mask the hidden parameters of a URI, and its username and password.
     */
    public function uri(string $uri): string
    {
        $uri = preg_replace_callback(
            '~([?&#;][^=?&#;]+=)[^&#]*~',
            fn (array $match): string => $this->isSafe($match[0]) ? $match[0] : $match[1].self::MASK,
            $uri,
        ) ?? self::MASK;

        // The scheme may be missing, cURL accepts "user:password@example.com" as well.
        $uri = preg_replace('~(^(?:[a-z][a-z0-9+.-]*:/+)?|//)'.self::CREDENTIALS.'~i', '$1'.self::MASK.'@', $uri) ?? self::MASK;

        return $this->text($uri);
    }

    /**
     * @param  array<int, string>  $names
     * @return array<string, true>
     */
    private function normalizeAll(array $names): array
    {
        return array_fill_keys(array_diff(array_map($this->normalize(...), $names), ['']), true);
    }

    private function normalize(string $name): string
    {
        // PHP changes dots and spaces in the names of form fields to underscores.
        return str_replace(['-', '_', '.', ' '], '', strtolower($name));
    }
}
