<?php

namespace App\Support;

use Illuminate\Support\Collection;

/**
 * The question a custom column asks in the public form. Shared by team and volunteer columns.
 */
final class CustomFieldQuestion
{
    public const MAX_LENGTH = 255;

    /**
     * Keeps the stored question when the request does not mention it; an empty one removes it.
     *
     * @param  array<string, mixed>  $input
     * @return array{ok: true, question: ?string}|array{ok: false, error: string}
     */
    public static function validate(array $input, ?string $existing): array
    {
        if (! array_key_exists('question', $input)) {
            return ['ok' => true, 'question' => $existing];
        }

        $raw = $input['question'];
        if ($raw !== null && ! is_scalar($raw)) {
            return ['ok' => false, 'error' => 'Ungültige Frage.'];
        }

        $question = trim((string) $raw);
        if (mb_strlen($question) > self::MAX_LENGTH) {
            return ['ok' => false, 'error' => 'Frage darf maximal '.self::MAX_LENGTH.' Zeichen haben.'];
        }

        return ['ok' => true, 'question' => $question === '' ? null : $question];
    }

    /**
     * JOIN and HERO print `label` next to the input, so the form gets the question there.
     *
     * @param  list<array<string, mixed>>  $columns
     * @param  Collection<int, \App\Models\EventTeamField|\App\Models\EventVolunteerField>  $fields
     * @return list<array<string, mixed>>
     */
    public static function asFormLabels(array $columns, Collection $fields): array
    {
        $questions = $fields->pluck('question', 'field_key');

        return array_map(function (array $column) use ($questions) {
            if (($column['kind'] ?? '') === 'custom') {
                $column['label'] = $questions->get($column['field_key'] ?? '') ?: $column['label'];
            }

            return $column;
        }, $columns);
    }
}
