<?php

declare(strict_types=1);

namespace Curlpit\Tests;

final class IfMiddlewareTest extends PipelineTestCase
{
    /** counter = 0; 3 nested Ifs, each increments once. */
    private function threeNested(int $outerEq = 0, int $middleEq = 1, int $innerEq = 2): array
    {
        return [
            self::set('c', 0),
            self::if(self::whenAttr('c', 'eq', $outerEq), [
                self::inc('c'),
                self::if(self::whenAttr('c', 'eq', $middleEq), [
                    self::inc('c'),
                    self::if(self::whenAttr('c', 'eq', $innerEq), [self::inc('c')]),
                ]),
            ]),
            self::respondWith('c'),
        ];
    }

    public function testThreeNestedIfsIncrementToThree(): void
    {
        $this->assertSame('3', $this->body($this->threeNested()));
    }

    public function testFalseOuterConditionSkipsEverythingInside(): void
    {
        $this->assertSame('0', $this->body($this->threeNested(outerEq: 99)));
    }

    public function testFalseMiddleConditionStopsAfterTheOuterIncrement(): void
    {
        $this->assertSame('1', $this->body($this->threeNested(middleEq: 99)));
    }

    public function testFalseInnerConditionStopsAfterTwo(): void
    {
        $this->assertSame('2', $this->body($this->threeNested(innerEq: 99)));
    }

    public function testElseBranch(): void
    {
        $this->assertSame('else', $this->body([
            self::set('c', 1),
            self::if(self::whenAttr('c', 'eq', 2), [self::set('r', 'then')], [self::set('r', 'else')]),
            self::respondWith('r'),
        ]));
    }

    public function testIfNestedInsideElse(): void
    {
        $this->assertSame('inner-then', $this->body([
            self::set('c', 5),
            self::if(self::whenAttr('c', 'eq', 1), [self::set('r', 'outer-then')], [
                self::if(self::whenAttr('c', 'eq', 5), [self::set('r', 'inner-then')], [self::set('r', 'inner-else')]),
            ]),
            self::respondWith('r'),
        ]));
    }

    public function testSiblingIfsDoNotCollideOnGeneratedLabels(): void
    {
        $this->assertSame('2', $this->body([
            self::set('c', 0),
            self::if(self::whenAttr('c', 'eq', 0), [self::inc('c')]),
            self::if(self::whenAttr('c', 'eq', 1), [self::inc('c')]),
            self::if(self::whenAttr('c', 'eq', 2), [self::set('never', 1)], [self::set('else_ran', 1)]),
            self::respondWith('c'),
        ]));
    }

    public function testCodeAfterAnIfRunsExactlyOnce(): void
    {
        $this->assertSame('1', $this->body([
            self::set('c', 0),
            self::if(self::whenAttr('c', 'eq', 0), [self::set('x', 1)], [self::set('x', 2)]),
            self::inc('c'),
            self::respondWith('c'),
        ]));
    }

    public function testAliasesAreResolvedInsideThenAndElseBranches(): void
    {
        $r = $this->runConfig([
            'use' => [
                'Set'  => self::NS . 'SetVariableMiddleware',
                'If'   => self::NS . 'IfMiddleware',
                'Halt' => self::NS . 'HaltMiddleware',
            ],
            'middleware' => [
                ['Set' => ['name' => 'c', 'value' => 1]],
                ['If'  => [
                    'condition' => self::whenAttr('c', 'eq', 1),
                    'then'      => [['If' => ['condition' => self::whenAttr('c', 'eq', 1), 'then' => [['Set' => ['name' => 'r', 'value' => 'deep']]]]]],
                ]],
                ['Halt' => ['body_attr' => 'r']],
            ],
        ]);

        $this->assertSame('deep', (string) $r->getBody());
    }
}
