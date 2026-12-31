<?php

namespace Tests\Feature;

use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Print\TeamSignAssembler;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ActsAsEventUser;
use Tests\TestCase;

class PrintTeamSignApiTest extends TestCase
{
    use ActsAsEventUser;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Print team-sign API tests require sqlite.');
        }

        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        $this->actingAsEventUser([1]);
        Schema::dropAllTables();
        Schema::create('event', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->date('date')->nullable();
        });
        Schema::create('event_program', function (Blueprint $table) {
            $table->unsignedInteger('event');
            $table->unsignedInteger('first_program');
        });
        Schema::create('plan', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('event');
        });
        Schema::create('m_first_program', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
            $table->unsignedInteger('sequence')->default(0);
        });
        Schema::create('team', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('event');
            $table->unsignedInteger('first_program');
            $table->integer('team_number_hot')->nullable();
            $table->string('name');
            $table->string('organization')->nullable();
            $table->string('location')->nullable();
        });
        Schema::create('team_plan', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('plan');
            $table->unsignedInteger('team');
            $table->integer('noshow')->nullable();
        });
        Schema::create('logo', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('path')->nullable();
        });
        Schema::create('event_logo', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->unsignedInteger('logo');
            $table->unsignedInteger('sort_order')->default(0);
        });

        DB::table('event')->insert(['id' => 1, 'date' => '2027-01-23']);
        DB::table('plan')->insert(['id' => 1, 'event' => 1]);
        DB::table('m_first_program')->insert([
            ['id' => 2, 'name' => 'EXPLORE', 'sequence' => 1],
            ['id' => 3, 'name' => 'CHALLENGE', 'sequence' => 2],
        ]);
        $this->seedTeam(1, 3, 'π-Raten mit einem wirklich außergewöhnlich langen Teamnamen aus Brandenburg', 0);
        $this->seedTeam(2, 2, 'Legofüchse', 0);
        $this->seedTeam(3, 3, 'Nicht da', 1);
    }

    public function test_assembler_skips_noshow_and_sorts_by_program(): void
    {
        $names = array_column(app(TeamSignAssembler::class)->assemble(1, 1, [2, 3])['teams'], 'name');

        $this->assertCount(2, $names);
        $this->assertSame('Legofüchse', $names[0]);
    }

    public function test_assembler_filters_by_program(): void
    {
        $teams = app(TeamSignAssembler::class)->assemble(1, 1, [2])['teams'];

        $this->assertSame(['Legofüchse'], array_column($teams, 'name'));
    }

    public function test_download_returns_one_page_per_team(): void
    {
        $response = $this->postJson('/api/print/1/team-signs', ['program_ids' => [2, 3]])->assertOk();

        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertSame(2, preg_match_all('#/Type /Page\b#', $response->getContent()));
        $this->assertSame('FLOW_Teamschilder_(23.01.27).pdf', $response->headers->get('X-Filename'));
    }

    public function test_download_404_without_teams(): void
    {
        $this->postJson('/api/print/1/team-signs', ['program_ids' => []])
            ->assertStatus(404)
            ->assertExactJson(['error' => 'Keine Teams für die ausgewählten Programme.']);
    }

    private function seedTeam(int $id, int $program, string $name, int $noshow): void
    {
        DB::table('team')->insert([
            'id' => $id,
            'event' => 1,
            'first_program' => $program,
            'team_number_hot' => 1000 + $id,
            'name' => $name,
            'organization' => 'Gymnasium am Beispielweg',
            'location' => 'Potsdam',
        ]);
        DB::table('team_plan')->insert(['plan' => 1, 'team' => $id, 'noshow' => $noshow]);
    }
}
