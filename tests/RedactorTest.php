<?php

namespace Emargareten\ClientLogger\Tests;

use Emargareten\ClientLogger\Redactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RedactorTest extends TestCase
{
    #[DataProvider('matchingNames')]
    public function test_names_match_regardless_of_case_dashes_and_underscores(string $name)
    {
        $redactor = new Redactor(['api_key']);

        $this->assertTrue($redactor->hides($name));
        $this->assertFalse($redactor->isSafe("{$name}=x"));
    }

    public static function matchingNames(): array
    {
        return [['api_key'], ['API_KEY'], ['apiKey'], ['Api-Key'], ['apikey'], ['_api_key']];
    }

    public function test_names_are_not_matched_partially()
    {
        $redactor = new Redactor(['token']);

        foreach (['token_type', 'nextPageToken', 'page_token'] as $name) {
            $this->assertFalse($redactor->hides($name));
            $this->assertTrue($redactor->isSafe("{$name}=x"));
        }
    }

    public function test_nothing_is_hidden_without_names()
    {
        foreach ([[], ['', '-']] as $names) {
            $redactor = new Redactor($names);

            $this->assertSame(['' => 'a', 'token' => 'b=c'], $redactor->data(['' => 'a', 'token' => 'b=c']));
        }
    }

    public function test_masks_data_at_any_depth()
    {
        $data = [
            'secret' => ['nested' => 'value'],
            'users' => [['name' => 'A', 'Password' => 'x'], ['name' => 'B', 'Password' => null]],
            'url' => '/?password=x',
            'id' => 1,
        ];

        $this->assertSame([
            'secret' => '********',
            'users' => [['name' => 'A', 'Password' => '********'], ['name' => 'B', 'Password' => '********']],
            'url' => '[12 bytes]',
            'id' => 1,
        ], (new Redactor(['secret', 'password']))->data($data));
    }

    public function test_more_names_can_be_hidden_in_text()
    {
        $redactor = new Redactor(['a'], ['b']);

        $this->assertSame(['a' => '********', 'b' => 'x', 'c' => '[3 bytes]'], $redactor->data(['a' => 'x', 'b' => 'x', 'c' => 'b=x']));
        $this->assertSame('/?a=********&b=********', $redactor->uri('/?a=x&b=x'));
    }

    #[DataProvider('unsafeTexts')]
    public function test_describes_text_with_something_to_hide(string $text)
    {
        $this->assertSame('['.strlen($text).' bytes]', (new Redactor(['token']))->text($text));
    }

    public static function unsafeTexts(): array
    {
        return [
            'parameter' => ['a=b&token=x'],
            'nested parameter' => ['user[token][]=x'],
            'encoded parameter' => ['https%3A%2F%2Fexample.com%2F%3Ftoken%3Dx'],
            'parameter encoded twice' => ['next=%2Fcb%253Ftoken%253Dx'],
            'uri in html' => ['<a href="/?a=b&#038;token=x">'],
            'label' => ['Token: x'],
            'json' => ['{"token":"x"}'],
            'malformed json' => ['[1,{"token" : "x"'],
            'json in json' => ['{"a":"{\"token\":\"x\"}"}'],
            'single quotes' => ["{'token':'x'}"],
            'xml' => ['<r><ns:Token>x</ns:Token></r>'],
            'xml attribute' => ['<r token = "x"/>'],
            'escaped xml' => ['<r>&lt;token&gt;x&lt;/token&gt;</r>'],
            'utf-16' => ["t\0o\0k\0e\0n\0=\0x\0"],
            'credentials' => ['See https://user:x@example.com'],
            'username' => ['<//sk_live@example.com>; rel="next"'],
            'escaped credentials' => ['{"url":"https:\/\/user:x@example.com"}'],
            'password with slash' => ['mysql://root:pa/ss@db/app'],
        ];
    }

    #[DataProvider('safeTexts')]
    public function test_keeps_text_with_nothing_to_hide(string $text)
    {
        $this->assertSame($text, (new Redactor(['token']))->text($text));
    }

    public static function safeTexts(): array
    {
        return [
            'text' => ['R&D = 5, 100% of a+b%20c?'],
            'name without value' => ['The token expired, {{ token }}'],
            'uri' => ['https://example.com:8080/@user?to=me@example.com'],
            'html' => ['<p class="a">Mail me@example.com</p>'],
            'masked' => ['https://********@example.com/?token=********'],
        ];
    }

    #[DataProvider('uris')]
    public function test_masks_uris(string $uri, string $expected)
    {
        $this->assertSame($expected, (new Redactor(['token']))->uri($uri));
    }

    public static function uris(): array
    {
        return [
            'nothing to hide' => ['https://example.com/a?b=c%20d&token#e', 'https://example.com/a?b=c%20d&token#e'],
            'query' => ['https://example.com?token=x y&b=c', 'https://example.com?token=********&b=c'],
            'relative' => ['/callback?b=c&token="x"', '/callback?b=c&token=********'],
            'nested' => ['/?user[token]=x&token%5Ba%5D=x', '/?user[token]=********&token%5Ba%5D=********'],
            'fragment' => ['https://example.com#token=x&b=c', 'https://example.com#token=********&b=c'],
            'uri in parameter' => ['/?next=%2Fcb%3Ftoken%3Dx&b=c', '/?next=********&b=c'],
            'json in parameter' => ['/?data={"token":"x"}', '/?data=********'],
            'credentials' => ['https://user:pass@example.com/a', 'https://********@example.com/a'],
            'username' => ['https://sk_live@example.com', 'https://********@example.com'],
            'password with equals sign' => ['https://user:cGFzcw==@example.com/a?b=c', 'https://********@example.com/a?b=c'],
            'password with hash' => ['https://user:pa#ss@example.com/a', 'https://********@example.com/a'],
            'password with slash' => ['https://user:pa/ss@example.com/a', 'https://********@example.com/a'],
            'credentials without scheme' => ['user:pass@example.com/a?token=x', '********@example.com/a?token=********'],
            'port and at sign in path' => ['http://localhost:8080/@user', 'http://localhost:8080/@user'],
            'ipv6 address and at sign in path' => ['http://[::1]:8080/@user', 'http://[::1]:8080/@user'],
            'port and email address in query' => ['http://localhost:3000?to=me@example.com', 'http://localhost:3000?to=me@example.com'],
            'json instead of uri' => ['{"token":"x"}', '[13 bytes]'],
        ];
    }

    #[DataProvider('repeatedText')]
    public function test_long_text_is_checked_quickly(string $text)
    {
        $redactor = new Redactor(['token']);
        $text = str_repeat($text, 50000);
        $startedAt = hrtime(true);

        $redactor->uri($text);
        $redactor->text($text);

        $this->assertLessThan(3, (hrtime(true) - $startedAt) / 1e9);
    }

    public static function repeatedText(): array
    {
        return [['?a='], ['://a:b'], ['//a:b@/'], ['token '], ['token['], ['-_'], ['<a.'], ['&amp;'], ['%2525']];
    }

    public function test_text_is_described_when_it_can_not_be_checked()
    {
        $limits = ['pcre.jit' => ini_get('pcre.jit'), 'pcre.backtrack_limit' => ini_get('pcre.backtrack_limit')];

        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $redactor = new Redactor(['token']);

            $this->assertSame('[21 bytes]', $redactor->text('See /?a=b&token=LEAK.'));
            $this->assertStringNotContainsString('LEAK', $redactor->uri('https://user:LEAK@example.com/?token=LEAK'));
        } finally {
            array_walk($limits, fn (string $limit, string $name) => ini_set($name, $limit));
        }
    }
}
