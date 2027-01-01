<?php

namespace Tests\Feature;

use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;
use ZipArchive;

class PowerPointProbeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('PowerPoint probe tests require sqlite.');
        }

        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        $this->createSchema();
        $this->seedEvent();
    }

    public function test_everyone_may_fill_but_only_admins_store_or_delete_templates(): void
    {
        Storage::fake('local');
        $this->actingAsAdmin();
        $this->post('/api/powerpoint/templates', ['template' => $this->upload('{{Veranstaltung}}', 'Eröffnung.pptx')])
            ->assertOk();

        $this->actingAsAdmin(false);
        $this->getJson('/api/events/1/powerpoint/placeholders')->assertOk();
        $this->post('/api/events/1/powerpoint/fill', ['template' => $this->upload('{{Veranstaltung}}')])->assertOk();
        $this->getJson('/api/powerpoint/templates')->assertOk()->assertJsonCount(1, 'templates');
        $this->get('/api/powerpoint/templates/'.rawurlencode('Eröffnung.pptx'))->assertOk();
        $this->postJson('/api/events/1/powerpoint/templates/'.rawurlencode('Eröffnung.pptx').'/fill')->assertOk();

        $this->post('/api/powerpoint/templates', ['template' => $this->upload('x', 'Neu.pptx')])->assertForbidden();
        $this->deleteJson('/api/powerpoint/templates/'.rawurlencode('Eröffnung.pptx'))->assertForbidden();
        Storage::disk('local')->assertExists('pptx-vorlagen/Eröffnung.pptx');
        Storage::disk('local')->assertMissing('pptx-vorlagen/Neu.pptx');
    }

    public function test_placeholders_are_grouped_by_event_and_program(): void
    {
        $this->actingAsAdmin();

        $groups = $this->getJson('/api/events/1/powerpoint/placeholders')->assertOk()->json('groups');

        $this->assertSame(['Veranstaltung', 'Explore', 'Challenge'], array_column($groups, 'title'));
        $general = collect($groups[0]['items'])->pluck('value', 'key');
        $this->assertSame('Explore und Challenge Event Regio Leipzig', $general['Veranstaltung']);
        $this->assertSame('14.03.2027', $general['Datum']);
        $this->assertSame('Sonntag, 14. März 2027', $general['Datum.lang']);
        $this->assertSame('Hands on Leipzig', $general['Regionalpartner']);
        $this->assertSame('3', $general['Teams.Anzahl']);
        $this->assertSame('09:00', $general['Zeit.Eröffnung']);

        $conditions = collect($this->getJson('/api/events/1/powerpoint/placeholders')->json('conditions'))->pluck('holds', 'key');
        $this->assertTrue($conditions['Explore']);
        $this->assertTrue($conditions['Eröffnung.gemeinsam']);
        $this->assertFalse($conditions['Preisverleihung.gemeinsam']);
        $this->assertFalse($conditions['Mehrtägig']);
        $this->assertTrue($conditions['WLAN']);
        $this->assertSame('Code FLL eingeben', $general['WLAN.Hinweis']);

        $challenge = collect($groups[2]['items'])->pluck('value', 'key');
        $this->assertSame('<i>FIRST</i> LEGO League Challenge', $challenge['Challenge.Name']);
        $this->assertSame('Explore, <i>FIRST</i> LEGO League Challenge', $general['Programme'], 'Without an official name the short one stays.');
        $this->assertSame('2', $challenge['Challenge.Teams.Anzahl']);
        $this->assertSame('16:30', $challenge['Challenge.Zeit.Preisverleihung']);
    }

    public function test_two_explore_groups_split_teams_times_and_judge_groups(): void
    {
        DB::table('team')->insert([
            ['id' => 11, 'event' => 1, 'first_program' => 2, 'name' => 'E2', 'team_number_hot' => 5],
            ['id' => 12, 'event' => 1, 'first_program' => 2, 'name' => 'E3', 'team_number_hot' => 4],
        ]);
        $e1 = DB::table('team')->where('name', 'E1')->value('id');
        DB::table('team_plan')->insert([
            ['team' => 12, 'plan' => 1, 'team_number_plan' => 1],
            ['team' => $e1, 'plan' => 1, 'team_number_plan' => 3],
            ['team' => 11, 'plan' => 1, 'team_number_plan' => 2],
        ]);
        DB::table('m_parameter')->insert([
            ['id' => 51, 'name' => 'e1_teams', 'value' => '0'],
            ['id' => 52, 'name' => 'e2_teams', 'value' => '0'],
            ['id' => 53, 'name' => 'e1_lanes', 'value' => '0'],
        ]);
        DB::table('plan_param_value')->insert([
            ['plan' => 1, 'parameter' => 51, 'set_value' => '2'],
            ['plan' => 1, 'parameter' => 52, 'set_value' => '2'],
            ['plan' => 1, 'parameter' => 53, 'set_value' => '1'],
        ]);
        DB::table('m_activity_type_detail')->insert(['id' => 20, 'code' => 'e_with_team', 'first_program' => 2]);
        DB::table('activity_group')->insert([
            ['id' => 20, 'plan' => 1, 'activity_type_detail' => null, 'explore_group' => 1],
            ['id' => 21, 'plan' => 1, 'activity_type_detail' => null, 'explore_group' => 2],
        ]);
        DB::table('activity')->insert([
            ['activity_group' => 21, 'activity_type_detail' => 20, 'start' => '2027-03-14 15:30:00', 'public_time' => false],
            ['activity_group' => 20, 'activity_type_detail' => 20, 'start' => '2027-03-14 10:30:00', 'public_time' => false],
        ]);
        DB::table('m_role')->insert(['id' => 9, 'name' => 'Gutachter:in', 'first_program' => 2]);
        DB::table('event_staffing_role')->insert(['id' => 5, 'event' => 1, 'label' => 'Gutachter:in', 'group_label' => 'Gutachter:innen-Gruppe', 'm_role' => 9]);
        DB::table('event_staffing_group')->insert([
            ['id' => 5, 'event_staffing_role' => 5, 'group_index' => 1, 'surplus' => false],
            ['id' => 6, 'event_staffing_role' => 5, 'group_index' => 2, 'surplus' => false],
        ]);
        $this->actingAsAdmin();

        $response = $this->getJson('/api/events/1/powerpoint/placeholders')->assertOk();
        $data = app(\App\Pptx\PptxEventData::class);
        $lists = $data->listValues(\App\Models\Event::findOrFail(1));
        $this->assertSame(['E3', 'E2'], array_column($lists['Explore.Vormittag.Team'], 'Name'), 'Morning teams in plan order.');
        $this->assertSame(['E1'], array_column($lists['Explore.Nachmittag.Team'], 'Name'));
        $this->assertSame(['E1', 'E3', 'E2'], array_column($lists['Explore.Team'], 'Name'), 'All teams stay in one list too.');

        $values = collect($response->json('groups'))->flatMap(fn ($g) => collect($g['items'])->pluck('value', 'key'));
        $this->assertSame('10:30', $values['Explore.Zeit.Begutachtung']);
        $this->assertSame('15:30', $values['Explore.Zeit.Begutachtung.Nachmittag']);

        $conditions = collect($response->json('conditions'))->pluck('holds', 'key');
        $this->assertTrue($conditions['Explore.Nachmittag']);

        $judges = $data->groupListValues(\App\Models\Event::findOrFail(1))['Explore.Gutachter'];
        $this->assertStringEndsWith('(Vormittag)', $judges[0]['Gruppe']);
        $this->assertStringEndsWith('(Nachmittag)', $judges[1]['Gruppe']);
    }

    public function test_one_explore_group_offers_empty_half_day_lists(): void
    {
        $this->actingAsAdmin();

        $response = $this->getJson('/api/events/1/powerpoint/placeholders')->assertOk();
        $lists = collect($response->json('lists'))->keyBy('prefix');
        $this->assertSame(0, $lists['Explore.Vormittag.Team']['count']);
        $this->assertSame(0, $lists['Explore.Nachmittag.Team']['count']);
        $this->assertFalse(collect($response->json('conditions'))->pluck('holds', 'key')['Explore.Nachmittag']);
    }

    public function test_places_first_actions_and_groups_are_offered(): void
    {
        DB::table('m_activity_type_detail')->insert([
            ['id' => 10, 'code' => 'j_with_team'],
            ['id' => 11, 'code' => 'r_test_round'],
            ['id' => 12, 'code' => 'r_match'],
        ]);
        DB::table('activity_group')->insert([['id' => 2, 'plan' => 1, 'activity_type_detail' => null], ['id' => 3, 'plan' => 1, 'activity_type_detail' => 11]]);
        DB::table('room_type_room')->insert([
            ['event' => 1, 'room_type' => 1, 'room' => 1],
            ['event' => 1, 'room_type' => 2, 'room' => 2],
            ['event' => 1, 'room_type' => 3, 'room' => 3],
        ]);
        DB::table('room')->insert(['id' => 3, 'event' => 1, 'name' => 'Jury 2']);
        DB::table('activity')->where('activity_type_detail', 1)->update(['room_type' => 1]);
        DB::table('activity')->insert([
            ['activity_group' => 2, 'activity_type_detail' => 10, 'start' => '2027-03-14 10:00:00', 'room_type' => 3],
            ['activity_group' => 2, 'activity_type_detail' => 10, 'start' => '2027-03-14 10:00:00', 'room_type' => 2],
            ['activity_group' => 2, 'activity_type_detail' => 10, 'start' => '2027-03-14 11:00:00', 'room_type' => 1],
            ['activity_group' => 3, 'activity_type_detail' => 12, 'start' => '2027-03-14 10:20:00', 'room_type' => 1],
            ['activity_group' => 3, 'activity_type_detail' => 12, 'start' => '2027-03-14 10:25:00', 'room_type' => 1],
        ]);
        DB::table('m_role')->insert(['id' => 4, 'name' => 'Juror:in', 'first_program' => 3]);
        DB::table('event_staffing_role')->insert(['id' => 2, 'event' => 1, 'label' => 'Juror:in', 'group_label' => 'Jury-Gruppe', 'm_role' => 4]);
        DB::table('event_staffing_group')->insert([
            ['id' => 1, 'event_staffing_role' => 2, 'group_index' => 1, 'surplus' => false],
            ['id' => 2, 'event_staffing_role' => 2, 'group_index' => 2, 'surplus' => false],
            ['id' => 3, 'event_staffing_role' => 2, 'group_index' => 3, 'surplus' => true],
        ]);
        DB::table('event_staffing_assignment')->insert([
            ['volunteer_person' => 1, 'event_staffing_role' => 2, 'event_staffing_group' => 1],
            ['volunteer_person' => 2, 'event_staffing_role' => 2, 'event_staffing_group' => 1],
        ]);
        $this->actingAsAdmin();

        $response = $this->getJson('/api/events/1/powerpoint/placeholders')->assertOk();
        $values = collect($response->json('groups'))->flatMap(fn ($g) => collect($g['items'])->pluck('value', 'key'));
        $this->assertSame('Aula', $values['Ort.Eröffnung']);
        $this->assertSame('10:00', $values['Challenge.Zeit.Jury']);
        $this->assertSame('Jury 1, Jury 2', $values['Challenge.Ort.Jury']);
        $this->assertSame('10:20', $values['Challenge.Zeit.Testrunde']);
        $this->assertSame('Aula', $values['Challenge.Ort.Testrunde']);
        $this->assertSame('', $values['Explore.Zeit.Begutachtung']);

        $jury = collect($response->json('lists'))->firstWhere('prefix', 'Challenge.Jury');
        $this->assertTrue($jury['columns']);
        $this->assertSame(2, $jury['count']);
        $this->assertSame('Anna Adler', collect($jury['fields'])->firstWhere('field', 'Name')['example']);

        $table = '<a:tbl><a:tblGrid><a:gridCol w="900"/></a:tblGrid>'
            .'<a:tr><a:tc><a:txBody><a:p><a:r><a:t>{{Challenge.Jury.Gruppe}}</a:t></a:r></a:p></a:txBody></a:tc></a:tr>'
            .'<a:tr><a:tc><a:txBody><a:p><a:r><a:t>{{Challenge.Jury.Name}}</a:t></a:r></a:p></a:txBody></a:tc></a:tr></a:tbl>';
        $slide = $this->slideOf($this->post('/api/events/1/powerpoint/fill', ['template' => $this->upload('', 'Jury.pptx', $table)])
            ->assertOk()->json('file'));
        preg_match_all('#<a:t>(.*?)</a:t>#', $slide, $texts);
        $this->assertSame(['Jury-Gruppe 1', 'Jury-Gruppe 2', 'Anna Adler', 'Zoe Zander', ''], $texts[1]);
        $this->assertSame(2, substr_count($slide, '<a:gridCol w="450"/>'));
    }

    public function test_fill_returns_the_filled_file_and_unknown_placeholders(): void
    {
        $this->actingAsAdmin();

        $response = $this->post('/api/events/1/powerpoint/fill', [
            'template' => $this->upload('{{Veranstaltung}} am {{Datum}}, {{Explore.Teams.Anzahl}} Teams {{Quatsch}}'),
        ])->assertOk();

        $this->assertSame(['Quatsch'], $response->json('unknown'));
        $this->assertStringEndsWith('.pptx', $response->json('filename'));

        $path = tempnam(sys_get_temp_dir(), 'pptx-out');
        file_put_contents($path, base64_decode($response->json('file')));
        $zip = new ZipArchive;
        $zip->open($path);
        $slide = (string) $zip->getFromName('ppt/slides/slide1.xml');
        $zip->close();
        unlink($path);

        $this->assertStringContainsString('<a:t>Explore und Challenge Event Regio Leipzig am 14.03.2027, 1 Teams {{Quatsch}}</a:t>', $slide);
    }

    public function test_fill_rejects_other_files(): void
    {
        $this->actingAsAdmin();

        $this->post('/api/events/1/powerpoint/fill', [
            'template' => UploadedFile::fake()->createWithContent('plan.pdf', '%PDF'),
        ])->assertStatus(422);
    }

    public function test_prepared_templates_can_be_stored_replaced_filled_downloaded_and_deleted(): void
    {
        Storage::fake('local');
        $this->actingAsAdmin();

        $this->getJson('/api/powerpoint/templates')->assertOk()
            ->assertJson(['templates' => [], 'max' => 5]);

        $stored = $this->post('/api/powerpoint/templates', ['template' => $this->upload('{{Datum}}', 'Eröffnung.pptx')])
            ->assertOk();
        $this->assertFalse($stored->json('replaced'));
        $this->assertSame(['Eröffnung.pptx'], array_column($stored->json('templates'), 'name'));

        $replaced = $this->post('/api/powerpoint/templates', ['template' => $this->upload('{{Veranstaltung}}', 'Eröffnung.pptx')])
            ->assertOk();
        $this->assertTrue($replaced->json('replaced'));
        $this->assertCount(1, $replaced->json('templates'));

        $filled = $this->postJson('/api/events/1/powerpoint/templates/'.rawurlencode('Eröffnung.pptx').'/fill')->assertOk();
        $this->assertStringContainsString('<a:t>Explore und Challenge Event Regio Leipzig</a:t>', $this->slideOf($filled->json('file')));
        $this->assertStringContainsString('Eroeffnung', $filled->json('filename'));

        $download = $this->get('/api/powerpoint/templates/'.rawurlencode('Eröffnung.pptx'))->assertOk();
        $this->assertStringContainsString('{{Veranstaltung}}', $this->slideOf(base64_encode($download->streamedContent())));

        $this->deleteJson('/api/powerpoint/templates/'.rawurlencode('Eröffnung.pptx'))->assertOk()
            ->assertJson(['templates' => []]);
        $this->postJson('/api/events/1/powerpoint/templates/'.rawurlencode('Eröffnung.pptx').'/fill')->assertNotFound();
    }

    public function test_at_most_five_templates_are_kept(): void
    {
        Storage::fake('local');
        $this->actingAsAdmin();

        foreach (range(1, 5) as $i) {
            $this->post('/api/powerpoint/templates', ['template' => $this->upload('x', "Vorlage $i.pptx")])->assertOk();
        }

        $this->post('/api/powerpoint/templates', ['template' => $this->upload('x', 'Vorlage 6.pptx')])->assertStatus(422);
        $this->post('/api/powerpoint/templates', ['template' => $this->upload('y', 'Vorlage 3.pptx')])->assertOk();
        $this->assertCount(5, $this->getJson('/api/powerpoint/templates')->json('templates'));
    }

    public function test_templates_reject_other_files_and_unsafe_names(): void
    {
        Storage::fake('local');
        $this->actingAsAdmin();

        $this->post('/api/powerpoint/templates', [
            'template' => UploadedFile::fake()->createWithContent('plan.pdf', '%PDF'),
        ])->assertStatus(422);
        $this->post('/api/powerpoint/templates', [
            'template' => UploadedFile::fake()->createWithContent('kaputt.pptx', 'kein zip'),
        ])->assertStatus(422);
        $this->get('/api/powerpoint/templates/'.rawurlencode('../.env'))->assertNotFound();
    }

    public function test_lists_are_offered_with_counts_and_examples(): void
    {
        $this->actingAsAdmin();

        $lists = collect($this->getJson('/api/events/1/powerpoint/placeholders')->assertOk()->json('lists'))->keyBy('prefix');

        $this->assertSame(3, $lists['Team']['count']);
        $this->assertSame(2, $lists['Challenge.Team']['count']);
        $this->assertSame('Jury 1', $lists['Raum']['fields'][0]['example']);
        $this->assertSame('Anna Adler', $lists['Helfer']['fields'][0]['example']);
        $this->assertSame('Moderation', collect($lists['Helfer']['fields'])->firstWhere('field', 'Aufgabe')['example']);
        $this->assertSame(2, $lists['Challenge.Termin']['count']);
        $this->assertSame(1, $lists['Explore.Termin']['count']);
    }

    public function test_fill_repeats_a_paragraph_per_list_entry(): void
    {
        $this->actingAsAdmin();

        $response = $this->post('/api/events/1/powerpoint/fill', [
            'template' => $this->upload('{{Challenge.Team.Name}} aus {{Veranstaltung}}'),
        ])->assertOk();

        $slide = $this->slideOf($response->json('file'));
        $this->assertStringContainsString('<a:t>C1 aus Explore und Challenge Event Regio Leipzig</a:t>', $slide);
        $this->assertStringContainsString('<a:t>C2 aus Explore und Challenge Event Regio Leipzig</a:t>', $slide);
        $this->assertSame([], $response->json('unknown'));
    }

    public function test_images_are_offered_with_previews(): void
    {
        $this->actingAsAdmin();
        $image = imagecreatetruecolor(4, 4);
        ob_start();
        imagepng($image);
        DB::table('event')->where('id', 1)->update(['qrcode' => base64_encode((string) ob_get_clean())]);

        $images = collect($this->getJson('/api/events/1/powerpoint/placeholders')->assertOk()->json('images'))->keyBy('key');

        $this->assertSame([], $images['Logos']['previews']);
        $this->assertStringStartsWith('data:image/png;base64,', $images['QR.Plan']['previews'][0]);
        $this->assertSame([], $images['QR.WLAN']['previews']);
        $this->assertSame(['/flow/fll_challenge_hs.png'], $images['Challenge.Logo']['previews']);
        $this->assertCount(2, $images['Logos.Programme']['previews']);
    }

    private function slideOf(string $base64): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pptx-out');
        file_put_contents($path, base64_decode($base64));
        $zip = new ZipArchive;
        $zip->open($path);
        $slide = (string) $zip->getFromName('ppt/slides/slide1.xml');
        $zip->close();
        unlink($path);

        return $slide;
    }

    private function actingAsAdmin(bool $admin = true): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isFlowAdmin')->andReturn($admin);
        $user->shouldReceive('hasEventAccess')->andReturn(true);
        $this->actingAs($user);
    }

    private function upload(string $text, string $name = 'Eröffnung.pptx', string $extra = ''): UploadedFile
    {
        $slide = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
            .'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">'
            .'<p:cSld><p:spTree><p:sp><p:txBody><a:p><a:r><a:t>'.htmlspecialchars($text, ENT_XML1).'</a:t></a:r></a:p>'
            .'</p:txBody></p:sp>'.$extra.'</p:spTree></p:cSld></p:sld>';

        $path = tempnam(sys_get_temp_dir(), 'pptx-in');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('ppt/presentation.xml', '<p:presentation/>');
        $zip->addFromString('ppt/slides/slide1.xml', $slide);
        $zip->close();

        return new UploadedFile($path, $name, null, null, true);
    }

    private function createSchema(): void
    {
        Schema::create('m_season', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        Schema::create('regional_partner', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('region')->nullable();
        });
        Schema::create('event', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->unsignedBigInteger('regional_partner')->nullable();
            $t->unsignedBigInteger('season')->nullable();
            $t->date('date')->nullable();
            $t->integer('days')->default(1);
            $t->string('link')->nullable();
            $t->string('wifi_ssid')->nullable();
            $t->string('wifi_password')->nullable();
            $t->text('wifi_instruction')->nullable();
            $t->text('qrcode')->nullable();
            $t->text('wifi_qrcode')->nullable();
        });
        Schema::create('logo', function (Blueprint $t) {
            $t->id();
            $t->string('path');
        });
        Schema::create('event_logo', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('event');
            $t->unsignedBigInteger('logo');
            $t->integer('sort_order')->default(0);
        });
        Schema::create('m_first_program', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->integer('sequence')->default(0);
            $t->string('color_hex')->nullable();
            $t->string('logo_stem')->nullable();
            $t->string('official_name')->nullable();
        });
        Schema::create('event_program', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('event');
            $t->unsignedBigInteger('first_program');
        });
        Schema::create('team', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('event');
            $t->unsignedBigInteger('first_program');
            $t->string('name');
            $t->integer('team_number_hot')->nullable();
            $t->string('organization')->nullable();
            $t->string('location')->nullable();
        });
        Schema::create('plan', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('event');
            $t->dateTime('last_change')->nullable();
        });
        Schema::create('activity_group', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('plan');
            $t->unsignedBigInteger('activity_type_detail')->nullable();
            $t->unsignedTinyInteger('explore_group')->nullable();
        });
        Schema::create('room_type_room', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('event');
            $t->unsignedBigInteger('room_type');
            $t->unsignedBigInteger('room');
        });
        Schema::create('m_activity_type_detail', function (Blueprint $t) {
            $t->id();
            $t->string('code');
            $t->string('name')->default('');
            $t->unsignedBigInteger('first_program')->nullable();
        });
        Schema::create('activity', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('activity_group');
            $t->unsignedBigInteger('activity_type_detail');
            $t->dateTime('start');
            $t->boolean('public_time')->default(false);
            $t->integer('explore_group')->nullable();
            $t->unsignedBigInteger('extra_block')->nullable();
            $t->unsignedBigInteger('room_type')->nullable();
        });
        Schema::create('extra_block', function (Blueprint $t) {
            $t->id();
            $t->string('type')->nullable();
            $t->string('name')->nullable();
            $t->unsignedBigInteger('first_program')->nullable();
        });
        Schema::create('room', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('event');
            $t->string('name');
            $t->string('navigation_instruction')->nullable();
            $t->integer('sequence')->default(0);
            $t->boolean('is_accessible')->default(false);
        });
        Schema::create('volunteer_person', function (Blueprint $t) {
            $t->id();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('organization')->nullable();
        });
        Schema::create('event_volunteer_roster', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('event');
            $t->unsignedBigInteger('volunteer_person');
            $t->timestamp('cancelled_at')->nullable();
        });
        Schema::create('m_role', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->unsignedBigInteger('first_program')->nullable();
            $t->integer('sequence')->default(0);
        });
        Schema::create('event_staffing_role', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('event');
            $t->string('label')->nullable();
            $t->string('group_label')->nullable();
            $t->integer('sequence')->default(0);
            $t->unsignedBigInteger('m_role')->nullable();
        });
        Schema::create('event_staffing_group', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('event_staffing_role')->nullable();
            $t->integer('group_index')->nullable();
            $t->boolean('surplus')->default(false);
        });
        Schema::create('event_staffing_assignment', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('volunteer_person');
            $t->unsignedBigInteger('event_staffing_role');
            $t->unsignedBigInteger('event_staffing_group')->nullable();
        });
        Schema::create('m_parameter', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('value')->nullable();
        });
        Schema::create('plan_param_value', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('plan');
            $t->unsignedBigInteger('parameter');
            $t->string('set_value')->nullable();
        });
        Schema::create('team_plan', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('team');
            $t->unsignedBigInteger('plan');
            $t->integer('team_number_plan')->nullable();
        });
    }

    private function seedEvent(): void
    {
        DB::table('m_season')->insert(['id' => 1, 'name' => 'SHIFT']);
        DB::table('regional_partner')->insert(['id' => 1, 'name' => 'Hands on Leipzig', 'region' => 'Sachsen']);
        DB::table('event')->insert(['id' => 1, 'name' => 'Regio Leipzig', 'regional_partner' => 1, 'season' => 1, 'date' => '2027-03-14', 'wifi_ssid' => 'HoT-Gast', 'wifi_instruction' => ' Code FLL eingeben ']);
        DB::table('m_first_program')->insert([
            ['id' => 2, 'name' => 'EXPLORE', 'display_name' => 'Explore', 'sequence' => 1, 'logo_stem' => 'fll_explore', 'official_name' => null],
            ['id' => 3, 'name' => 'CHALLENGE', 'display_name' => 'Challenge', 'sequence' => 2, 'logo_stem' => 'fll_challenge', 'official_name' => '<i>FIRST</i> LEGO League Challenge'],
        ]);
        DB::table('event_program')->insert([['event' => 1, 'first_program' => 3], ['event' => 1, 'first_program' => 2]]);
        DB::table('team')->insert([
            ['event' => 1, 'first_program' => 2, 'name' => 'E1'],
            ['event' => 1, 'first_program' => 3, 'name' => 'C1'],
            ['event' => 1, 'first_program' => 3, 'name' => 'C2'],
        ]);
        DB::table('plan')->insert(['id' => 1, 'event' => 1]);
        DB::table('activity_group')->insert(['id' => 1, 'plan' => 1]);
        DB::table('m_activity_type_detail')->insert([['id' => 1, 'code' => 'g_opening'], ['id' => 2, 'code' => 'c_awards'], ['id' => 3, 'code' => 'e_lunch']]);
        DB::table('activity')->insert([
            ['activity_group' => 1, 'activity_type_detail' => 1, 'start' => '2027-03-14 09:00:00', 'public_time' => true],
            ['activity_group' => 1, 'activity_type_detail' => 2, 'start' => '2027-03-14 16:30:00', 'public_time' => true],
            // Explore has something on that day too, so joint times count for it.
            ['activity_group' => 1, 'activity_type_detail' => 3, 'start' => '2027-03-14 10:00:00', 'public_time' => false],
        ]);
        DB::table('m_activity_type_detail')->where('id', 3)->update(['name' => 'Mittag Explore', 'first_program' => 2]);
        DB::table('m_activity_type_detail')->where('id', 1)->update(['name' => 'Gemeinsame Eröffnung']);
        DB::table('m_activity_type_detail')->where('id', 2)->update(['name' => 'Preisverleihung Challenge', 'first_program' => 3]);
        DB::table('room')->insert([
            ['event' => 1, 'name' => 'Aula', 'sequence' => 2, 'is_accessible' => true],
            ['event' => 1, 'name' => 'Jury 1', 'sequence' => 1, 'is_accessible' => false],
        ]);
        DB::table('volunteer_person')->insert([
            ['id' => 1, 'first_name' => 'Zoe', 'last_name' => 'Zander', 'organization' => 'HTWK'],
            ['id' => 2, 'first_name' => 'Anna', 'last_name' => 'Adler', 'organization' => null],
        ]);
        DB::table('event_volunteer_roster')->insert([['event' => 1, 'volunteer_person' => 1], ['event' => 1, 'volunteer_person' => 2]]);
        DB::table('event_staffing_role')->insert(['id' => 1, 'event' => 1, 'label' => 'Moderation']);
        DB::table('event_staffing_assignment')->insert(['volunteer_person' => 2, 'event_staffing_role' => 1]);
    }
}
