<?php

namespace Tests\Unit;

use App\Print\ActionText;
use PHPUnit\Framework\TestCase;

/**
 * Grey italics for the volunteer team without scoring, plain italics for other names.
 */
class ActionTextTest extends TestCase
{
    public function test_nothing_styled_gives_null(): void
    {
        $this->assertNull(ActionText::html('Robot-Game — Team A', []));
        $this->assertNull(ActionText::html('Robot-Game — Team A', ['Team B'], ['Team C']));
        $this->assertNull(ActionText::html('', ['x'], ['y']));
    }

    public function test_volunteer_name_is_grey_italic_and_the_rest_plain(): void
    {
        $html = ActionText::html('Robot-Game — Team A, Team B (ohne Wertung)', [], ['Team B (ohne Wertung)']);

        $this->assertSame(
            'Robot-Game — Team A, <i><font color="#6b7280">Team B (ohne Wertung)</font></i>',
            $html,
        );
    }

    public function test_italic_and_volunteer_names_are_styled_apart(): void
    {
        $html = ActionText::html('Robot-Game — Team A, Team B (ohne Wertung)', ['Team A'], ['Team B (ohne Wertung)']);

        $this->assertStringContainsString('<i>Team A</i>', $html);
        $this->assertStringContainsString('<i><font color="#6b7280">Team B (ohne Wertung)</font></i>', $html);
    }

    public function test_a_volunteer_name_inside_an_italic_name_stays_volunteer(): void
    {
        $html = ActionText::html('Team B (ohne Wertung)', ['Team B (ohne Wertung)'], ['Team B (ohne Wertung)']);

        $this->assertSame('<i><font color="#6b7280">Team B (ohne Wertung)</font></i>', $html);
    }

    public function test_special_characters_are_escaped(): void
    {
        $html = ActionText::html('A & B <x>', ['A & B'], []);

        $this->assertSame('<i>A &amp; B</i> &lt;x&gt;', $html);
    }
}
