<?php

namespace App\Services\CustomFields;

use InvalidArgumentException;
use Throwable;

/**
 * Evaluator formula field kustom `calculated` (T8B-CF1, #1637) — murni PHP + BCMath, tanpa `eval()`.
 *
 * Mendukung operator `+ - * /`, tanda kurung, literal angka, fungsi `ROUND(x, n)`, `MIN(a, b)`,
 * `MAX(a, b)`, `ABS(x)`, dan referensi `{field_code}`. Batas: panjang 500 karakter, 64 token,
 * kedalaman AST 16, skala kerja BCMath 8. Nilai `null` dikembalikan bersih untuk operand hilang,
 * pembagian nol, formula rusak, atau hasil di luar batas DECIMAL(18,6) (bagian bulat > 12 digit).
 */
final class CustomFieldFormulaEvaluator
{
    public const MAX_LENGTH = 500;

    public const MAX_TOKENS = 64;

    public const MAX_DEPTH = 16;

    private const WORK_SCALE = 8;

    private const MAX_INTEGER_DIGITS = 12;

    private const MAX_ROUND_SCALE = 12;

    /**
     * @var array<string, int>
     */
    private const FUNCTIONS = [
        'ROUND' => 2,
        'MIN' => 2,
        'MAX' => 2,
        'ABS' => 1,
    ];

    /**
     * @var array<string, array{int, bool}> operator => [precedence, rightAssociative]
     */
    private const OPERATORS = [
        'u+' => [4, true],
        'u-' => [4, true],
        '*' => [3, false],
        '/' => [3, false],
        '+' => [2, false],
        '-' => [2, false],
    ];

    public function isValid(string $formula): bool
    {
        try {
            $this->parse($formula);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function validate(string $formula): bool
    {
        return $this->isValid($formula);
    }

    public function assertValid(string $formula): void
    {
        $this->parse($formula);
    }

    /**
     * @param  array<string, mixed>  $variables
     */
    public function evaluate(string $formula, array $variables, int $scale = 2): ?string
    {
        try {
            $ast = $this->parse($formula);
            $value = $this->evaluateNode($ast, $variables);
        } catch (Throwable) {
            return null;
        }

        if ($value === null) {
            return null;
        }

        $scale = max(0, min(6, $scale));
        $rounded = $this->roundHalfUp($value, $scale);

        if (! $this->withinIntegerBound($rounded)) {
            return null;
        }

        return $rounded;
    }

    /**
     * @return list<string>
     */
    public function referencedFields(string $formula): array
    {
        try {
            $tokens = $this->tokenize($formula);
        } catch (Throwable) {
            return [];
        }

        $fields = [];

        foreach ($tokens as $token) {
            if ($token['type'] === 'field') {
                $fields[] = $token['value'];
            }
        }

        return array_values(array_unique($fields));
    }

    /**
     * @return array<string, mixed>
     */
    private function parse(string $formula): array
    {
        $tokens = $this->tokenize($formula);
        $rpn = $this->toRpn($tokens);

        return $this->buildAst($rpn);
    }

    /**
     * @return list<array{type: string, value: string}>
     */
    private function tokenize(string $formula): array
    {
        if (trim($formula) === '' || strlen($formula) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('Formula is empty or too long.');
        }

        $tokens = [];
        $length = strlen($formula);
        $index = 0;

        while ($index < $length) {
            $char = $formula[$index];

            if (ctype_space($char)) {
                $index++;

                continue;
            }

            if (ctype_digit($char) || ($char === '.' && $index + 1 < $length && ctype_digit($formula[$index + 1]))) {
                if (preg_match('/\G(?:\d+(?:\.\d+)?|\.\d+)/', $formula, $match, 0, $index) !== 1) {
                    throw new InvalidArgumentException('Invalid number literal.');
                }

                $number = str_starts_with($match[0], '.') ? '0' . $match[0] : $match[0];
                $tokens[] = ['type' => 'number', 'value' => $number];
                $index += strlen($match[0]);
            } elseif ($char === '{') {
                $close = strpos($formula, '}', $index + 1);

                if ($close === false) {
                    throw new InvalidArgumentException('Unclosed field reference.');
                }

                $code = substr($formula, $index + 1, $close - $index - 1);

                if (preg_match('/^[a-z][a-z0-9_]{0,59}$/', $code) !== 1) {
                    throw new InvalidArgumentException('Invalid field reference.');
                }

                $tokens[] = ['type' => 'field', 'value' => $code];
                $index = $close + 1;
            } elseif (ctype_alpha($char)) {
                if (preg_match('/\G[A-Za-z][A-Za-z0-9_]*/', $formula, $match, 0, $index) !== 1) {
                    throw new InvalidArgumentException('Invalid identifier.');
                }

                $name = strtoupper($match[0]);

                if (! isset(self::FUNCTIONS[$name])) {
                    throw new InvalidArgumentException('Unknown function.');
                }

                $tokens[] = ['type' => 'func', 'value' => $name];
                $index += strlen($match[0]);
            } elseif (in_array($char, ['+', '-', '*', '/'], true)) {
                $tokens[] = ['type' => 'op', 'value' => $char];
                $index++;
            } elseif ($char === '(') {
                $tokens[] = ['type' => 'lparen', 'value' => '('];
                $index++;
            } elseif ($char === ')') {
                $tokens[] = ['type' => 'rparen', 'value' => ')'];
                $index++;
            } elseif ($char === ',') {
                $tokens[] = ['type' => 'comma', 'value' => ','];
                $index++;
            } else {
                throw new InvalidArgumentException('Unexpected character.');
            }

            if (count($tokens) > self::MAX_TOKENS) {
                throw new InvalidArgumentException('Too many tokens.');
            }
        }

        if ($tokens === []) {
            throw new InvalidArgumentException('Formula is empty.');
        }

        return $tokens;
    }

    /**
     * @param  list<array{type: string, value: string}>  $tokens
     * @return list<array{type: string, value: string}>
     */
    private function toRpn(array $tokens): array
    {
        $output = [];
        $operators = [];
        $previous = null;

        foreach ($tokens as $position => $token) {
            $type = $token['type'];

            if ($type === 'number' || $type === 'field') {
                $output[] = $token;
            } elseif ($type === 'func') {
                $next = $tokens[$position + 1] ?? null;

                if ($next === null || $next['type'] !== 'lparen') {
                    throw new InvalidArgumentException('Function must be followed by parentheses.');
                }

                $operators[] = $token;
            } elseif ($type === 'op') {
                $value = $token['value'];

                if (in_array($previous, [null, 'op', 'lparen', 'comma'], true)) {
                    if ($value !== '+' && $value !== '-') {
                        throw new InvalidArgumentException('Unexpected binary operator.');
                    }

                    $value = 'u' . $value;
                }

                [$precedence, $rightAssociative] = self::OPERATORS[$value];

                while ($operators !== []) {
                    $top = $operators[array_key_last($operators)];

                    if ($top['type'] !== 'op') {
                        break;
                    }

                    [$topPrecedence] = self::OPERATORS[$top['value']];

                    if ($topPrecedence > $precedence || ($topPrecedence === $precedence && ! $rightAssociative)) {
                        array_pop($operators);
                        $output[] = $top;
                    } else {
                        break;
                    }
                }

                $operators[] = ['type' => 'op', 'value' => $value];
            } elseif ($type === 'lparen') {
                $operators[] = $token;
            } elseif ($type === 'comma') {
                $foundParen = false;

                while ($operators !== []) {
                    $top = array_pop($operators);

                    if ($top['type'] === 'lparen') {
                        $operators[] = $top;
                        $foundParen = true;
                        break;
                    }

                    $output[] = $top;
                }

                if (! $foundParen) {
                    throw new InvalidArgumentException('Misplaced comma.');
                }
            } elseif ($type === 'rparen') {
                $foundParen = false;

                while ($operators !== []) {
                    $top = array_pop($operators);

                    if ($top['type'] === 'lparen') {
                        $foundParen = true;
                        break;
                    }

                    $output[] = $top;
                }

                if (! $foundParen) {
                    throw new InvalidArgumentException('Unbalanced parentheses.');
                }

                if ($operators !== [] && $operators[array_key_last($operators)]['type'] === 'func') {
                    $output[] = array_pop($operators);
                }
            }

            $previous = $type;
        }

        while ($operators !== []) {
            $top = array_pop($operators);

            if ($top['type'] === 'lparen' || $top['type'] === 'func') {
                throw new InvalidArgumentException('Unbalanced expression.');
            }

            $output[] = $top;
        }

        return $output;
    }

    /**
     * @param  list<array{type: string, value: string}>  $rpn
     * @return array<string, mixed>
     */
    private function buildAst(array $rpn): array
    {
        $stack = [];

        foreach ($rpn as $token) {
            $type = $token['type'];

            if ($type === 'number' || $type === 'field') {
                $stack[] = ['kind' => $type, 'value' => $token['value'], 'depth' => 1];
            } elseif ($type === 'op') {
                $operator = $token['value'];

                if ($operator === 'u+' || $operator === 'u-') {
                    $argument = array_pop($stack);

                    if ($argument === null) {
                        throw new InvalidArgumentException('Missing unary operand.');
                    }

                    $depth = (int) $argument['depth'] + 1;

                    if ($depth > self::MAX_DEPTH) {
                        throw new InvalidArgumentException('Formula too deep.');
                    }

                    $stack[] = ['kind' => 'unary', 'op' => $operator, 'arg' => $argument, 'depth' => $depth];
                } else {
                    $right = array_pop($stack);
                    $left = array_pop($stack);

                    if ($left === null || $right === null) {
                        throw new InvalidArgumentException('Missing binary operand.');
                    }

                    $depth = max((int) $left['depth'], (int) $right['depth']) + 1;

                    if ($depth > self::MAX_DEPTH) {
                        throw new InvalidArgumentException('Formula too deep.');
                    }

                    $stack[] = ['kind' => 'binary', 'op' => $operator, 'left' => $left, 'right' => $right, 'depth' => $depth];
                }
            } elseif ($type === 'func') {
                $name = $token['value'];
                $arity = self::FUNCTIONS[$name];

                if (count($stack) < $arity) {
                    throw new InvalidArgumentException('Missing function argument.');
                }

                $arguments = [];

                for ($i = 0; $i < $arity; $i++) {
                    $argument = array_pop($stack);
                    $arguments[] = $argument;
                }

                $arguments = array_reverse($arguments);
                $depth = 1;

                foreach ($arguments as $argument) {
                    $depth = max($depth, (int) $argument['depth'] + 1);
                }

                if ($depth > self::MAX_DEPTH) {
                    throw new InvalidArgumentException('Formula too deep.');
                }

                $stack[] = ['kind' => 'func', 'name' => $name, 'args' => $arguments, 'depth' => $depth];
            }
        }

        if (count($stack) !== 1) {
            throw new InvalidArgumentException('Incomplete expression.');
        }

        return $stack[0];
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $variables
     */
    private function evaluateNode(array $node, array $variables): ?string
    {
        $kind = $node['kind'] ?? null;

        if ($kind === 'number') {
            return $this->numeric((string) $node['value']);
        }

        if ($kind === 'field') {
            $code = (string) $node['value'];

            return array_key_exists($code, $variables) ? $this->numeric($variables[$code]) : null;
        }

        if ($kind === 'unary') {
            $value = $this->evaluateNode($node['arg'], $variables);

            if ($value === null) {
                return null;
            }

            $result = ($node['op'] ?? null) === 'u-' ? bcsub('0', $value, self::WORK_SCALE) : $value;

            return $this->withinIntegerBound($result) ? $result : null;
        }

        if ($kind === 'binary') {
            $left = $this->evaluateNode($node['left'], $variables);
            $right = $this->evaluateNode($node['right'], $variables);

            if ($left === null || $right === null) {
                return null;
            }

            $result = match ($node['op'] ?? null) {
                '+' => bcadd($left, $right, self::WORK_SCALE),
                '-' => bcsub($left, $right, self::WORK_SCALE),
                '*' => bcmul($left, $right, self::WORK_SCALE),
                '/' => bccomp($right, '0', self::WORK_SCALE) === 0
                    ? null
                    : bcdiv($left, $right, self::WORK_SCALE),
                default => null,
            };

            if ($result === null || ! $this->withinIntegerBound($result)) {
                return null;
            }

            return $result;
        }

        if ($kind === 'func') {
            $arguments = [];

            foreach ($node['args'] as $argumentNode) {
                $value = $this->evaluateNode($argumentNode, $variables);

                if ($value === null) {
                    return null;
                }

                $arguments[] = $value;
            }

            return $this->evaluateFunction((string) $node['name'], $arguments);
        }

        return null;
    }

    /**
     * @param  list<string>  $arguments
     */
    private function evaluateFunction(string $name, array $arguments): ?string
    {
        if ($name === 'ABS') {
            $value = $arguments[0];

            return bccomp($value, '0', self::WORK_SCALE) < 0
                ? bcsub('0', $value, self::WORK_SCALE)
                : $value;
        }

        if ($name === 'MIN' || $name === 'MAX') {
            $comparison = bccomp($arguments[0], $arguments[1], self::WORK_SCALE);

            if ($name === 'MIN') {
                return $comparison <= 0 ? $arguments[0] : $arguments[1];
            }

            return $comparison >= 0 ? $arguments[0] : $arguments[1];
        }

        if ($name === 'ROUND') {
            $scaleText = $arguments[1];

            if (preg_match('/^-?\d+$/', $scaleText) !== 1) {
                return null;
            }

            $scale = (int) $scaleText;

            if ($scale < 0 || $scale > self::MAX_ROUND_SCALE) {
                return null;
            }

            $result = $this->roundHalfUp($arguments[0], $scale);

            return $this->withinIntegerBound($result) ? $result : null;
        }

        return null;
    }

    private function numeric(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            return preg_match('/^-?(?:\d+(?:\.\d+)?|\.\d+)$/', $trimmed) === 1 ? $trimmed : null;
        }

        if (is_float($value)) {
            $text = rtrim(rtrim(sprintf('%.8F', $value), '0'), '.');

            return $text === '' || $text === '-0' ? '0' : $text;
        }

        return null;
    }

    private function roundHalfUp(string $value, int $scale): string
    {
        if (bccomp($value, '0', self::WORK_SCALE) === 0) {
            return bcadd('0', '0', $scale);
        }

        $half = '0.' . str_repeat('0', $scale) . '5';
        $adjusted = bccomp($value, '0', self::WORK_SCALE) < 0
            ? bcsub($value, $half, $scale + 1)
            : bcadd($value, $half, $scale + 1);

        return bcadd($adjusted, '0', $scale);
    }

    private function withinIntegerBound(string $value): bool
    {
        $unsigned = ltrim($value, '-');
        $integerPart = explode('.', $unsigned, 2)[0];
        $integerPart = ltrim($integerPart, '0');

        return strlen($integerPart) <= self::MAX_INTEGER_DIGITS;
    }
}
