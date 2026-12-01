<?php

declare(strict_types=1);

namespace StubbeDev\LaravelStoli\Broadcasting;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Broadcasting\PrivateChannel;
use PhpToken;
use ReflectionMethod;
use StubbeDev\LaravelStoli\ClassNameResolver;
use StubbeDev\LaravelStoli\Items\ChannelType;

final class ChannelTargets
{
    public const DYNAMIC = '{}';

    private const CHANNELS = [
        Channel::class => ChannelType::Public,
        PrivateChannel::class => ChannelType::Private,
        PresenceChannel::class => ChannelType::Presence,
    ];

    private const NAMES = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];

    private const IGNORED = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];

    /** @var list<PhpToken> */
    private array $tokens = [];

    private int $at = 0;

    public function __construct(private readonly ClassNameResolver $classNames = new ClassNameResolver) {}

    /**
     * @return list<array{ChannelType, string}>|null
     */
    public function of(ReflectionMethod $method): ?array
    {
        $this->tokens = self::body($method) ?? [];
        $this->at = 0;

        if ($this->tokens === [] || ! $this->take(T_RETURN)) {
            return null;
        }

        $targets = $this->expression($method);

        return $targets !== null && $this->take(';') && ! isset($this->tokens[$this->at]) ? $targets : null;
    }

    /**
     * @return list<array{ChannelType, string}>|null
     */
    private function expression(ReflectionMethod $method): ?array
    {
        if ($this->take('[')) {
            return $this->list($method, ']');
        }

        if ($this->take(T_ARRAY)) {
            return $this->take('(') ? $this->list($method, ')') : null;
        }

        $target = $this->channel($method);

        return $target === null ? null : [$target];
    }

    /**
     * @return list<array{ChannelType, string}>|null
     */
    private function list(ReflectionMethod $method, string $close): ?array
    {
        $targets = [];

        while (! $this->take($close)) {
            $target = $this->channel($method);

            if ($target === null) {
                return null;
            }

            $targets[] = $target;

            if (! $this->take(',') && ! $this->peek($close)) {
                return null;
            }
        }

        return $targets;
    }

    /**
     * @return array{ChannelType, string}|null
     */
    private function channel(ReflectionMethod $method): ?array
    {
        $name = $this->tokens[$this->at + 1] ?? null;

        if (! $this->take(T_NEW) || $name === null || ! $name->is(self::NAMES)) {
            return null;
        }

        $this->at++;
        $class = $this->classNames->resolve($name->text, $method->getDeclaringClass());
        $type = $class === null ? null : self::CHANNELS[$class] ?? null;

        if ($type === null || ! $this->take('(')) {
            return null;
        }

        $template = $this->concatenation();

        return $template === null ? null : [$type, $template];
    }

    private function concatenation(): ?string
    {
        $template = '';

        while (true) {
            $template .= $this->part() ?? self::DYNAMIC;

            if ($this->take(')')) {
                return preg_replace('/(?:'.preg_quote(self::DYNAMIC, '/').')+/', self::DYNAMIC, $template);
            }

            if (! $this->take('.')) {
                return null;
            }
        }
    }

    private function part(): ?string
    {
        $token = $this->tokens[$this->at] ?? null;

        if ($token !== null && $token->is(T_CONSTANT_ENCAPSED_STRING)) {
            $next = $this->tokens[$this->at + 1] ?? null;

            if ($next !== null && ($next->text === '.' || $next->text === ')')) {
                $this->at++;

                return self::unquote($token->text);
            }
        }

        if ($token !== null && $token->text === '"') {
            return $this->interpolated();
        }

        $depth = 0;

        for (; isset($this->tokens[$this->at]); $this->at++) {
            $text = $this->tokens[$this->at]->text;

            if ($depth === 0 && ($text === '.' || $text === ')' || $text === ',')) {
                return null;
            }

            if (in_array($text, ['(', '[', '{'], true) || $this->tokens[$this->at]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                $depth--;
            }
        }

        return null;
    }

    private function interpolated(): string
    {
        $template = '';

        for ($this->at++; isset($this->tokens[$this->at]) && $this->tokens[$this->at]->text !== '"'; $this->at++) {
            $token = $this->tokens[$this->at];
            $template .= $token->is(T_ENCAPSED_AND_WHITESPACE) ? stripcslashes($token->text) : self::DYNAMIC;
        }

        $this->at++;

        return $template;
    }

    private static function unquote(string $literal): string
    {
        $inner = substr($literal, 1, -1);

        return $literal[0] === "'" ? str_replace(['\\\\', "\\'"], ['\\', "'"], $inner) : stripcslashes($inner);
    }

    /**
     * @phpstan-impure
     */
    private function take(int|string $kind): bool
    {
        if (! $this->peek($kind)) {
            return false;
        }

        $this->at++;

        return true;
    }

    private function peek(int|string $kind): bool
    {
        return isset($this->tokens[$this->at]) && $this->tokens[$this->at]->is($kind);
    }

    /**
     * @return list<PhpToken>|null
     */
    private static function body(ReflectionMethod $method): ?array
    {
        $file = $method->getFileName();
        $start = $method->getStartLine();
        $end = $method->getEndLine();
        $lines = $file === false || $start === false || $end === false ? false : @file($file);

        if ($lines === false) {
            return null;
        }

        $tokens = array_values(array_filter(
            PhpToken::tokenize("<?php\n".implode('', array_slice($lines, $start - 1, $end - $start + 1))),
            static fn (PhpToken $token): bool => ! $token->is([...self::IGNORED, T_OPEN_TAG]),
        ));
        $open = null;

        foreach ($tokens as $index => $token) {
            if ($token->is(T_FUNCTION) && ($tokens[$index + 1] ?? null)?->text === $method->getName()) {
                $open = $index + 2;

                break;
            }
        }

        for ($depth = 0; $open !== null && isset($tokens[$open]); $open++) {
            $depth += match ($tokens[$open]->text) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };

            if ($depth === 0 && $tokens[$open]->text === '{') {
                break;
            }
        }

        if ($open === null || ! isset($tokens[$open])) {
            return null;
        }

        $body = [];

        for ($depth = 1, $index = $open + 1; isset($tokens[$index]); $index++) {
            $token = $tokens[$index];

            if ($token->text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($token->text === '}' && --$depth === 0) {
                return $body;
            }

            $body[] = $token;
        }

        return null;
    }
}
