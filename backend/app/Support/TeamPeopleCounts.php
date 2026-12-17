<?php

namespace App\Support;

use App\Http\Controllers\Api\DrahtController;
use App\Models\Event;
use App\Models\Team;

final class TeamPeopleCounts
{
    public function __construct(
        private readonly DrahtController $drahtController,
    ) {}

    /**
     * @return array<int, int|null> team.id => people_count
     */
    public static function countsByTeamIdForEvent(Event $event): array
    {
        $breakdowns = self::breakdownsByTeamIdForEvent($event);
        $result = [];
        foreach ($breakdowns as $teamId => $breakdown) {
            $result[$teamId] = $breakdown['total'] ?? null;
        }

        return $result;
    }

    /**
     * @return array<int, array{coaches: int, players: int, total: int, players_age_out_of_range: int, players_complete: bool|null, team_data_deadline: string|null}|null>
     */
    public static function breakdownsByTeamIdForEvent(Event $event): array
    {
        return app(self::class)->computeBreakdowns($event);
    }

    /**
     * @return array{coaches: int, players: int, total: int, players_age_out_of_range: int}|null
     */
    public static function breakdownForTeam(Event $event, int $teamId): ?array
    {
        return self::breakdownsByTeamIdForEvent($event)[$teamId] ?? null;
    }

    /**
     * persons / photo_orphans / photo_answered / photo_buckets: see TeamPhotoConsents::syncTeams().
     *
     * @return array<int, array<string, mixed>|null>
     */
    private function computeBreakdowns(Event $event): array
    {
        $event->loadMissing('programs');
        $teams = Team::query()->where('event', $event->id)->get();
        $result = array_fill_keys($teams->pluck('id')->all(), null);
        $personsByTeamId = [];

        foreach ($event->programs as $program) {
            $drahtId = (int) ($program->draht_id ?? 0);
            if ($drahtId <= 0) {
                continue;
            }

            $firstProgramId = (int) ($program->first_program ?? 0);
            $programTeams = $teams->where('first_program', $firstProgramId);
            if ($programTeams->isEmpty()) {
                continue;
            }

            $peopleData = $this->fetchPeople($drahtId);
            if ($peopleData === null) {
                continue;
            }

            unset($peopleData['total_players'], $peopleData['total_coaches']);
            $deadline = is_string($peopleData['team_data_deadline'] ?? null) && $peopleData['team_data_deadline'] !== ''
                ? $peopleData['team_data_deadline']
                : null;
            unset($peopleData['team_data_deadline']);
            $answersDeadline = is_string($peopleData['answers_deadline'] ?? null) && $peopleData['answers_deadline'] !== ''
                ? $peopleData['answers_deadline']
                : $deadline;
            unset($peopleData['answers_deadline']);

            foreach ($programTeams as $team) {
                $hot = (int) ($team->team_number_hot ?? 0);
                if ($hot <= 0) {
                    continue;
                }

                $teamData = $peopleData[(string) $hot] ?? $peopleData[$hot] ?? null;
                if (! is_array($teamData)) {
                    continue;
                }

                $coaches = is_array($teamData['coaches'] ?? null) ? count($teamData['coaches']) : 0;
                $players = TeamPlayers::serializeList($teamData['players'] ?? null);
                $personsByTeamId[$team->id] = TeamPhotoConsents::personsFromTeamData($teamData);
                $result[$team->id] = [
                    'coaches' => $coaches,
                    'players' => count($players),
                    'total' => $coaches + count($players),
                    'answers_deadline' => $answersDeadline,
                    'players_age_out_of_range' => TeamPlayers::countAgeOutOfRange(
                        $players,
                        TeamPlayers::ageRule($teamData['player_age_rule'] ?? null),
                    ),
                    'players_complete' => array_key_exists('players_complete', $teamData)
                        ? (bool) $teamData['players_complete']
                        : null,
                    'team_data_deadline' => $deadline,
                ];
            }
        }

        // Fotoerlaubnis per person (team members and coaches), kept in FLOW.
        foreach (TeamPhotoConsents::syncTeams($event->id, $personsByTeamId) as $teamId => $consent) {
            $result[$teamId]['persons'] = $consent['persons'];
            $result[$teamId]['photo_orphans'] = $consent['orphans'];
            $result[$teamId]['photo_answered'] = $consent['answered'];
            $result[$teamId]['photo_buckets'] = $consent['buckets'];
        }

        return $result;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchPeople(int $drahtEventId): ?array
    {
        $response = $this->drahtController->getPeople($drahtEventId);
        if ($response->getStatusCode() !== 200) {
            return null;
        }

        $data = $response->getData(true);

        return is_array($data) ? $data : null;
    }
}
