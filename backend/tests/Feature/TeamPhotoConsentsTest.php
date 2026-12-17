<?php

namespace Tests\Feature;

use App\Support\TeamPhotoConsents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\TeamPhotoConsentSchema;
use Tests\TestCase;

class TeamPhotoConsentsTest extends TestCase
{
    use TeamPhotoConsentSchema;

    private const TEAM = 7;

    private const EVENT = 1;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Photo consent tests require sqlite.');
        }

        $this->createPhotoConsentTables();
        foreach (['event_team_photo_consent', 'event_team_roster_snapshot'] as $table) {
            DB::table($table)->delete();
        }
    }

    public function test_keys_ignore_case_and_spacing_and_duplicates_collapse(): void
    {
        $persons = TeamPhotoConsents::personsFromTeamData([
            'players' => [
                ['firstname' => ' Ada  Lou ', 'name' => 'Ahrens', 'birthday' => '2014-05-05'],
                ['firstname' => 'ada lou', 'name' => 'AHRENS', 'birthday' => '2014-05-05'],
                ['firstname' => '', 'name' => '', 'birthday' => null],
            ],
            'coaches' => [
                ['firstname' => 'Cora', 'name' => 'Coach', 'email' => 'Cora@Example.test'],
                ['firstname' => 'Max', 'name' => 'Manual'],
            ],
        ]);

        $this->assertSame(
            ['p:ada lou|ahrens|2014-05-05', 'c:cora@example.test', 'c:max|manual'],
            array_column($persons, 'key'),
        );
        $this->assertSame(['player', 'coach', 'co_coach'], array_column($persons, 'role'));
    }

    public function test_first_sync_takes_over_photo_answers_from_draht(): void
    {
        $result = $this->sync([
            $this->player('Ada', 'A', '2014-05-05', 'yes'),
            $this->player('Ben', 'B', '2013-01-01', 'no'),
            $this->player('Cem', 'C', '2012-01-01', ''),
        ]);

        $this->assertSame(['granted', 'denied', null], $this->statuses($result));
        $this->assertSame('import', $result['persons'][0]['photo_consent']['source']);
        $this->assertSame(['unknown' => 1, 'yes' => 1, 'no' => 1], $result['buckets']);

        // Later DRAHT answers are not imported again: the coach answers in JOIN now.
        $again = $this->sync([
            $this->player('Ada', 'A', '2014-05-05', 'yes'),
            $this->player('Ben', 'B', '2013-01-01', 'no'),
            $this->player('Cem', 'C', '2012-01-01', 'yes'),
        ]);
        $this->assertSame(['granted', 'denied', null], $this->statuses($again));
    }

    public function test_a_corrected_name_keeps_the_consent(): void
    {
        $this->sync([$this->player('Ada', 'A', '2014-05-05'), $this->player('Ben', 'B', '2013-01-01')]);
        $this->grant('p:ada|a|2014-05-05');

        $result = $this->sync([$this->player('Ada', 'Ahrens', '2014-05-05'), $this->player('Ben', 'B', '2013-01-01')]);

        $this->assertSame(['granted', null], $this->statuses($result));
        $this->assertSame('p:ada|ahrens|2014-05-05', $result['persons'][0]['key']);
        $this->assertSame([], $result['orphans']);
    }

    public function test_a_replaced_person_does_not_inherit_the_consent(): void
    {
        $this->sync([$this->player('Ada', 'A', '2014-05-05')]);
        $this->grant('p:ada|a|2014-05-05');

        $result = $this->sync([$this->player('Max', 'M', '2015-02-02')]);

        $this->assertSame([null], $this->statuses($result));
        $this->assertCount(1, $result['orphans']);
        $this->assertSame('p:ada|a|2014-05-05', $result['orphans'][0]['key']);
    }

    public function test_remove_and_add_in_one_step_is_not_taken_as_a_rename(): void
    {
        $this->sync([$this->player('Ada', 'A', '2014-05-05'), $this->player('Ben', 'B', '2013-01-01')]);
        $this->grant('p:ada|a|2014-05-05');

        $result = $this->sync([$this->player('Ben', 'B', '2013-01-01'), $this->player('Ada', 'Neu', '2014-05-05')]);

        $this->assertSame([null, null], $this->statuses($result));
        $this->assertCount(1, $result['orphans']);
    }

    public function test_a_returning_person_gets_the_consent_back(): void
    {
        $this->sync([$this->player('Ada', 'A', '2014-05-05'), $this->player('Ben', 'B', '2013-01-01')]);
        $this->grant('p:ada|a|2014-05-05');

        $this->sync([$this->player('Ben', 'B', '2013-01-01')]);
        $result = $this->sync([$this->player('Ben', 'B', '2013-01-01'), $this->player('Ada', 'A', '2014-05-05')]);

        $this->assertSame([null, 'granted'], $this->statuses($result));
    }

    public function test_reordering_keeps_every_consent(): void
    {
        $this->sync([$this->player('Ada', 'A', '2014-05-05'), $this->player('Ben', 'B', '2013-01-01')]);
        $this->grant('p:ada|a|2014-05-05');

        $result = $this->sync([$this->player('Ben', 'B', '2013-01-01'), $this->player('Ada', 'A', '2014-05-05')]);

        $this->assertSame([null, 'granted'], $this->statuses($result));
    }

    public function test_coaches_are_counted_and_follow_their_email(): void
    {
        $coach = ['firstname' => 'Cora', 'name' => 'Coach', 'email' => 'cora@example.test'];
        $this->sync([$this->player('Ada', 'A', '2014-05-05')], [$coach]);
        $this->grant('c:cora@example.test', 'coach');

        $result = $this->sync([$this->player('Ada', 'A', '2014-05-05')], [['firstname' => 'Cora', 'name' => 'Neu', 'email' => 'cora@example.test']]);

        $this->assertSame([null, 'granted'], $this->statuses($result));
        $this->assertSame(['unknown' => 1, 'yes' => 1, 'no' => 0], $result['buckets']);
    }

    public function test_orphan_can_be_assigned_to_a_person_without_consent(): void
    {
        $this->sync([$this->player('Ada', 'A', '2014-05-05')]);
        $this->grant('p:ada|a|2014-05-05');
        $result = $this->sync([$this->player('Max', 'M', '2015-02-02')]);

        TeamPhotoConsents::assignOrphan(self::TEAM, $result['orphans'][0]['key'], $result['persons'][0], 'rp@example.test');
        $after = $this->sync([$this->player('Max', 'M', '2015-02-02')]);

        $this->assertSame(['granted'], $this->statuses($after));
        $this->assertSame([], $after['orphans']);
    }

    /**
     * @param  list<array<string, mixed>>  $players
     * @param  list<array<string, mixed>>  $coaches
     * @return array<string, mixed>
     */
    private function sync(array $players, array $coaches = []): array
    {
        $persons = TeamPhotoConsents::personsFromTeamData(['players' => $players, 'coaches' => $coaches]);

        return TeamPhotoConsents::syncTeam(self::TEAM, self::EVENT, $persons);
    }

    private function grant(string $key, string $kind = 'player'): void
    {
        TeamPhotoConsents::set(self::TEAM, ['key' => $key, 'kind' => $kind, 'label' => $key], 'granted', TeamPhotoConsents::SOURCE_COACH, 'coach@example.test');
    }

    /**
     * @return array<string, string>
     */
    private function player(string $firstname, string $name, string $birthday, string $photo = ''): array
    {
        return ['firstname' => $firstname, 'name' => $name, 'gender' => '', 'birthday' => $birthday, 'photo' => $photo, 'meal' => ''];
    }

    /**
     * @param  array<string, mixed>  $result
     * @return list<string|null>
     */
    private function statuses(array $result): array
    {
        return array_map(fn (array $person) => $person['photo_consent']['status'] ?? null, $result['persons']);
    }
}
