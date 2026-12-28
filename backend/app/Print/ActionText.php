<?php

declare(strict_types=1);

namespace App\Print;

/**
 * Styled action text of the time tables: names in italics, and the volunteer team without scoring
 * (an odd team count) in grey italics, so it is told from an official match at a glance.
 */
final class ActionText
{
    public const VOLUNTEER_COLOR = '#6b7280';

    /**
     * @param  list<string>  $italic  names written in italics
     * @param  list<string>  $volunteer  names of the volunteer team, grey and in italics
     * @return string|null HTML for a cell, or null when nothing in the text is styled
     */
    public static function html(string $action, array $italic, array $volunteer = []): ?string
    {
        if ($action === '') {
            return null;
        }

        $parts = [['text' => $action, 'style' => '']];
        $parts = self::split($parts, $volunteer, 'v');
        $parts = self::split($parts, $italic, 'i');

        $styled = false;
        $html = '';
        foreach ($parts as $part) {
            $text = htmlspecialchars($part['text'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            if ($part['style'] === 'v') {
                $styled = true;
                $html .= '<i><font color="'.self::VOLUNTEER_COLOR.'">'.$text.'</font></i>';
            } elseif ($part['style'] === 'i') {
                $styled = true;
                $html .= '<i>'.$text.'</i>';
            } else {
                $html .= $text;
            }
        }

        return $styled ? $html : null;
    }

    /**
     * @param  list<array{text: string, style: string}>  $parts
     * @param  list<string>  $names
     * @return list<array{text: string, style: string}>
     */
    private static function split(array $parts, array $names, string $style): array
    {
        $whole = implode('', array_column($parts, 'text'));
        $found = [];
        foreach ($names as $name) {
            if (is_string($name) && $name !== '' && str_contains($whole, $name) && ! in_array($name, $found, true)) {
                $found[] = $name;
            }
        }
        usort($found, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        foreach ($found as $name) {
            $next = [];
            foreach ($parts as $part) {
                $pos = $part['style'] === '' ? mb_strpos($part['text'], $name) : false;
                if ($pos === false) {
                    $next[] = $part;

                    continue;
                }
                $before = mb_substr($part['text'], 0, $pos);
                $after = mb_substr($part['text'], $pos + mb_strlen($name));
                if ($before !== '') {
                    $next[] = ['text' => $before, 'style' => ''];
                }
                $next[] = ['text' => $name, 'style' => $style];
                if ($after !== '') {
                    $next[] = ['text' => $after, 'style' => ''];
                }
            }
            $parts = $next;
        }

        return $parts;
    }
}
