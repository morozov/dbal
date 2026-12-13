<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Grammar;

use Doctrine\DBAL\Grammar\ConditionEvaluator;
use Doctrine\DBAL\Grammar\GrammarException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConditionEvaluatorTest extends TestCase
{
    #[DataProvider('conditionProvider')]
    public function testEvaluate(string $condition, bool $expected): void
    {
        $evaluator = new ConditionEvaluator();

        self::assertSame($expected, $evaluator->evaluate($condition));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function conditionProvider(): iterable
    {
        yield 'macro' => ['X', false];
        yield 'defined()' => ['defined(X)', false];
        yield 'negation' => ['!X', true];
        yield 'conjunction' => ['!X && X', false];
        yield 'disjunction' => ['X || !X', true];
        yield 'conjunction binds tighter than disjunction' => ['!X || !X && X', true];
        yield 'parentheses' => ['(!X || !X) && X', false];
    }

    #[DataProvider('invalidConditionProvider')]
    public function testInvalidCondition(string $condition): void
    {
        $evaluator = new ConditionEvaluator();

        $this->expectException(GrammarException::class);
        $evaluator->evaluate($condition);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidConditionProvider(): iterable
    {
        yield 'unsupported operator' => ['A + B'];
        yield 'integer' => ['1'];
        yield 'trailing token' => ['A B'];
        yield 'unclosed parenthesis' => ['(A'];
        yield 'missing operand' => ['A &&'];
    }
}
