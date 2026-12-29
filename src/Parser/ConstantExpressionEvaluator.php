<?php
/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */

declare(strict_types=1);

namespace Horde\PhpConfigFile\Parser;

final class ConstantExpressionEvaluator
{
    public function evaluate(string $expression): EvaluationResult
    {
        $tokens = array_values(array_filter(
            TokenBuffer::tokenize($expression)->all(),
            static fn (Token $token): bool => !$token->isTrivia(),
        ));
        if ($tokens === []) {
            return new EvaluationResult(false);
        }

        $sign = 1;
        if (count($tokens) === 2 && in_array($tokens[0]->text, ['+', '-'], true)) {
            $sign = $tokens[0]->text === '-' ? -1 : 1;
            array_shift($tokens);
        }

        if (count($tokens) !== 1) {
            return new EvaluationResult(false);
        }

        $token = $tokens[0];
        if ($token->text === 'true' || $token->text === 'false') {
            return new EvaluationResult(true, $token->text === 'true');
        }
        if ($token->text === 'null') {
            return new EvaluationResult(true, null);
        }
        if ($token->id === T_LNUMBER) {
            return new EvaluationResult(true, $sign * $this->parseInteger($token->text));
        }
        if ($token->id === T_DNUMBER) {
            return new EvaluationResult(true, $sign * (float) $token->text);
        }
        if ($token->id === T_CONSTANT_ENCAPSED_STRING) {
            return new EvaluationResult(true, stripcslashes(substr($token->text, 1, -1)));
        }

        return new EvaluationResult(false);
    }

    private function parseInteger(string $value): int
    {
        if (str_starts_with(strtolower($value), '0x')) {
            return (int) hexdec(substr($value, 2));
        }
        if (str_starts_with(strtolower($value), '0b')) {
            return (int) bindec(substr($value, 2));
        }
        if (strlen($value) > 1 && $value[0] === '0') {
            return (int) octdec($value);
        }

        return (int) $value;
    }
}
