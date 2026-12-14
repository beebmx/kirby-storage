<?php

namespace Beebmx\KirbyStorage\Content;

use Kirby\Exception\InvalidArgumentException;

class Credentials
{
    /**
     * @var array<int, array{0: int, 1: string}|string>
     */
    protected array $tokens = [];

    protected int $position = 0;

    public function __construct(string $php)
    {
        $ignored = [T_OPEN_TAG, T_CLOSE_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];

        $this->tokens = array_values(array_filter(
            token_get_all($php),
            fn (array|string $token) => is_string($token) || in_array($token[0], $ignored, true) === false
        ));
    }

    /**
     * @return array<array-key, mixed>
     */
    public static function decode(?string $php): array
    {
        if ($php === null || trim($php) === '') {
            return [];
        }

        try {
            return (new static($php))->parse();
        } catch (InvalidArgumentException) {
            return [];
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    public function parse(): array
    {
        $this->expect('return');
        $value = $this->value();

        if (is_array($value) === false) {
            throw new InvalidArgumentException('The credentials must be an array');
        }

        return $value;
    }

    protected function value(): mixed
    {
        $token = $this->next();
        $text = is_array($token) ? $token[1] : $token;

        return match (true) {
            $text === '[' => $this->array(']'),
            strtolower($text) === 'array' => $this->arrayAfter('(', ')'),
            $text === '-' => -$this->value(),
            is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING => $this->string($text),
            is_array($token) && $token[0] === T_LNUMBER => (int) $text,
            is_array($token) && $token[0] === T_DNUMBER => (float) $text,
            in_array(strtolower($text), ['true', 'false', 'null'], true) => match (strtolower($text)) {
                'true' => true,
                'false' => false,
                default => null,
            },
            default => throw new InvalidArgumentException('Unexpected "'.$text.'" in the credentials'),
        };
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function array(string $end): array
    {
        $array = [];

        while ($this->peek() !== $end) {
            $value = $this->value();

            if ($this->peek() === '=>') {
                $this->next();
                $array[$value] = $this->value();
            } else {
                $array[] = $value;
            }

            if ($this->peek() === ',') {
                $this->next();
            }
        }

        $this->next();

        return $array;
    }

    protected function string(string $literal): string
    {
        $quote = $literal[0];
        $content = substr($literal, 1, -1);

        if ($quote === "'") {
            return str_replace(['\\\\', "\\'"], ['\\', "'"], $content);
        }

        return stripcslashes($content);
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function arrayAfter(string $open, string $close): array
    {
        $this->expect($open);

        return $this->array($close);
    }

    protected function expect(string $text): void
    {
        $token = $this->next();

        if (strtolower(is_array($token) ? $token[1] : $token) !== $text) {
            throw new InvalidArgumentException('Expected "'.$text.'" in the credentials');
        }
    }

    /**
     * @return array{0: int, 1: string}|string
     */
    protected function next(): array|string
    {
        return $this->tokens[$this->position++] ?? throw new InvalidArgumentException('Unexpected end of the credentials');
    }

    protected function peek(): ?string
    {
        $token = $this->tokens[$this->position] ?? null;

        return is_array($token) ? $token[1] : $token;
    }
}
