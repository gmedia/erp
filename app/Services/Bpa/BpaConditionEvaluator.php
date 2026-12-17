<?php

declare(strict_types=1);

namespace App\Services\Bpa;

use App\Exceptions\ApiErrorException;

/**
 * Evaluator AST kondisi BPA tertutup (T8B-BPA2, #1641).
 *
 * - Tanpa `eval()` dan tanpa regex atas pola pengguna (mencegah ReDoS).
 * - Batas: kedalaman grup `all`/`any` <= 3 dan total predikat daun <= 20.
 * - Operator: eq, neq, gt, gte, lt, lte, in, not_in, contains, is_empty, not_empty.
 * - Perbandingan numerik (gt/gte/lt/lte serta eq/neq numerik) memakai `bccomp` skala 4.
 */
final class BpaConditionEvaluator
{
    public const MAX_DEPTH = 3;

    public const MAX_PREDICATES = 20;

    public const SCALE = 4;

    public const OPERATORS = [
        'eq',
        'neq',
        'gt',
        'gte',
        'lt',
        'lte',
        'in',
        'not_in',
        'contains',
        'is_empty',
        'not_empty',
    ];

    private const UNARY_OPERATORS = ['is_empty', 'not_empty'];

    private const NUMERIC_COMPARISON_OPERATORS = ['gt', 'gte', 'lt', 'lte'];

    private const MAX_FIELD_LENGTH = 80;

    private const MAX_LIST_VALUES = 100;

    /**
     * Validasi skema AST secara ketat; lempar 422 `bpa.invalid_condition_ast` bila tidak sah.
     */
    public function validate(array $ast): bool
    {
        $predicates = 0;
        $this->validateNode($ast, 0, $predicates);

        return true;
    }

    /**
     * Evaluasi AST terhadap payload skalar; melempar 422 bila AST tidak sah.
     *
     * @param  array<string, mixed>  $payload
     */
    public function evaluate(array $ast, array $payload): bool
    {
        $this->validate($ast);

        return $this->evaluateNode($ast, $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function matches(array $ast, array $payload): bool
    {
        return $this->evaluate($ast, $payload);
    }

    private function validateNode(array $node, int $depth, int &$predicates): void
    {
        if ($node === [] || array_is_list($node)) {
            $this->invalid();
        }

        $hasAll = array_key_exists('all', $node);
        $hasAny = array_key_exists('any', $node);

        if ($hasAll || $hasAny) {
            if (count($node) !== 1) {
                $this->invalid();
            }

            $nextDepth = $depth + 1;

            if ($nextDepth > self::MAX_DEPTH) {
                $this->invalid();
            }

            $children = $hasAll ? $node['all'] : $node['any'];

            if (! is_array($children) || ! array_is_list($children) || $children === []) {
                $this->invalid();
            }

            foreach ($children as $child) {
                if (! is_array($child)) {
                    $this->invalid();
                }

                $this->validateNode($child, $nextDepth, $predicates);
            }

            return;
        }

        $this->validateLeaf($node, $predicates);
    }

    private function validateLeaf(array $node, int &$predicates): void
    {
        foreach (array_keys($node) as $key) {
            if (! in_array($key, ['field', 'operator', 'value'], true)) {
                $this->invalid();
            }
        }

        $field = $node['field'] ?? null;
        $operator = $node['operator'] ?? null;

        if (! is_string($field) || ! $this->isValidFieldName($field)) {
            $this->invalid();
        }

        if (! is_string($operator) || ! in_array($operator, self::OPERATORS, true)) {
            $this->invalid();
        }

        $hasValue = array_key_exists('value', $node);
        $value = $node['value'] ?? null;

        if (in_array($operator, self::UNARY_OPERATORS, true)) {
            if ($hasValue && $value !== null) {
                $this->invalid();
            }
        } elseif (in_array($operator, self::NUMERIC_COMPARISON_OPERATORS, true)) {
            if (! $hasValue || ! $this->isNumericValue($value)) {
                $this->invalid();
            }
        } elseif (in_array($operator, ['in', 'not_in'], true)) {
            if (! $hasValue || ! is_array($value) || ! array_is_list($value)) {
                $this->invalid();
            }

            if ($value === [] || count($value) > self::MAX_LIST_VALUES) {
                $this->invalid();
            }

            foreach ($value as $item) {
                if (! is_scalar($item)) {
                    $this->invalid();
                }
            }
        } else {
            // eq, neq, contains: nilai pembanding wajib skalar non-null.
            if (! $hasValue || ! is_scalar($value)) {
                $this->invalid();
            }
        }

        $predicates++;

        if ($predicates > self::MAX_PREDICATES) {
            $this->invalid();
        }
    }

    private function isValidFieldName(string $field): bool
    {
        if ($field === '' || strlen($field) > self::MAX_FIELD_LENGTH) {
            return false;
        }

        $first = $field[0];

        if ($first < 'a' || $first > 'z') {
            return false;
        }

        $allowed = 'abcdefghijklmnopqrstuvwxyz0123456789_';

        return strspn($field, $allowed) === strlen($field);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function evaluateNode(array $node, array $payload): bool
    {
        if (array_key_exists('all', $node)) {
            foreach ($node['all'] as $child) {
                if (! $this->evaluateNode($child, $payload)) {
                    return false;
                }
            }

            return true;
        }

        if (array_key_exists('any', $node)) {
            foreach ($node['any'] as $child) {
                if ($this->evaluateNode($child, $payload)) {
                    return true;
                }
            }

            return false;
        }

        $field = (string) $node['field'];
        $operator = (string) $node['operator'];
        $actual = array_key_exists($field, $payload) ? $payload[$field] : null;
        $expected = $node['value'] ?? null;

        return match ($operator) {
            'eq' => $this->equals($actual, $expected),
            'neq' => ! $this->equals($actual, $expected),
            'gt' => $this->compare($actual, $expected, '>'),
            'gte' => $this->compare($actual, $expected, '>='),
            'lt' => $this->compare($actual, $expected, '<'),
            'lte' => $this->compare($actual, $expected, '<='),
            'in' => is_array($expected) && $this->inList($actual, $expected),
            'not_in' => is_array($expected) && ! $this->inList($actual, $expected),
            'contains' => $this->contains($actual, $expected),
            'is_empty' => $this->isEmpty($actual),
            'not_empty' => ! $this->isEmpty($actual),
            default => false,
        };
    }

    private function compare(mixed $actual, mixed $expected, string $operator): bool
    {
        if (! $this->isNumericValue($actual) || ! $this->isNumericValue($expected)) {
            return false;
        }

        $result = bccomp($this->toBcString($actual), $this->toBcString($expected), self::SCALE);

        return match ($operator) {
            '>' => $result > 0,
            '>=' => $result >= 0,
            '<' => $result < 0,
            '<=' => $result <= 0,
            default => false,
        };
    }

    private function equals(mixed $left, mixed $right): bool
    {
        if ($this->isNumericValue($left) && $this->isNumericValue($right)) {
            return bccomp($this->toBcString($left), $this->toBcString($right), self::SCALE) === 0;
        }

        if (is_bool($left) || is_bool($right)) {
            return is_bool($left) && is_bool($right) && $left === $right;
        }

        if ($left === null || $right === null) {
            return $left === $right;
        }

        if (is_scalar($left) && is_scalar($right)) {
            return (string) $left === (string) $right;
        }

        return false;
    }

    /**
     * @param  list<mixed>  $values
     */
    private function inList(mixed $actual, array $values): bool
    {
        foreach ($values as $value) {
            if ($this->equals($actual, $value)) {
                return true;
            }
        }

        return false;
    }

    private function contains(mixed $actual, mixed $expected): bool
    {
        if ($actual === null || $expected === null || ! is_scalar($actual) || ! is_scalar($expected)) {
            return false;
        }

        return str_contains((string) $actual, (string) $expected);
    }

    private function isEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    private function isNumericValue(mixed $value): bool
    {
        if (is_int($value)) {
            return true;
        }

        if (is_float($value)) {
            return is_finite($value);
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            return $trimmed !== '' && is_numeric($trimmed) && is_finite((float) $trimmed);
        }

        return false;
    }

    private function toBcString(mixed $value): string
    {
        if (is_int($value)) {
            $number = (string) $value;
        } elseif (is_float($value)) {
            $number = $this->formatFloat($value);
        } else {
            $raw = trim((string) $value);
            $number = stripos($raw, 'e') !== false
                ? $this->formatFloat((float) $raw)
                : $raw;
        }

        return bcadd($number, '0', self::SCALE);
    }

    private function formatFloat(float $value): string
    {
        $formatted = sprintf('%.10F', $value);
        $trimmed = rtrim(rtrim($formatted, '0'), '.');

        return ($trimmed === '' || $trimmed === '-0') ? '0' : $trimmed;
    }

    private function invalid(): never
    {
        throw ApiErrorException::translated(422, 'bpa.invalid_condition_ast', 'bpa.invalid_condition_ast');
    }
}
