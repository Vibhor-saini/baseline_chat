<?php

namespace Tests\Feature;

use App\Livewire\Admin\Users\Create;
use App\Livewire\Admin\Users\Edit;
use App\Livewire\Admin\Users\Import;
use App\Models\Conversation;
use App\Models\AdminActivity;
use App\Models\User;
use App\Services\UserCsv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Tests\TestCase;

class ImportUsersTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['is_admin' => true, 'email' => 'boss@team.test']);
    }

    private function page(string $csv)
    {
        return Livewire::actingAs($this->admin)->test(Import::class)
            ->set('file', UploadedFile::fake()->createWithContent('people.csv', $csv));
    }

    /** @return list<?string> */
    private function problems(string $csv): array
    {
        return array_column(UserCsv::read($csv)['rows'], 'problem');
    }

    public function test_people_are_shown_first_and_added_only_after_confirming(): void
    {
        $page = $this->page("name,email,role\nAsha Verma,Asha@Team.test,\nRavi Nair,ravi@team.test,Admin\n,none@team.test,\n")
            ->assertSee(['2 ready to add, 1 will be skipped', 'Name is missing', 'Line 4']);
        $this->assertSame(1, User::count());

        $page->call('import')->assertSee('2 people added.');

        $asha = User::firstWhere('email', 'asha@team.test');
        $this->assertFalse($asha->is_admin);
        $this->assertTrue(User::firstWhere('email', 'ravi@team.test')->is_admin);
        $this->assertSame(3, User::count());
        $this->assertSame(2, Conversation::where('user_one_id', $this->admin->id)->count());

        // The password shown really opens the account, and is not stored as it is
        $password = $page->get('created')[0]['password'];
        $this->assertNotSame($password, $asha->password);
        $this->assertTrue(Auth::validate(['email' => 'asha@team.test', 'password' => $password]));
        $this->assertNotSame($password, $page->get('created')[1]['password']);

        // Confirming twice adds nobody twice
        $page->call('import');
        $this->assertSame(3, User::count());

        $page->call('downloadPasswords')->assertFileDownloaded('new-users-' . now()->format('Y-m-d') . '.csv');
    }

    public function test_a_team_lead_is_added_changed_and_written_down(): void
    {
        $this->page("name,email,role\nTara Lead,tara@team.test,TL-2\n")->assertSee('TL')->call('import');
        $tara = User::firstWhere('email', 'tara@team.test');
        $this->assertSame([true, false, 'TL-2'], [$tara->is_tl, $tara->is_admin, $tara->roleName()]);
        $this->actingAs($tara)->get('/users')->assertRedirect(route('chat.index'));   // a TL is no admin

        Livewire::actingAs($this->admin)->test(Edit::class, ['user' => $tara])->assertSet('is_tl', true)->assertSee('Team lead (TL)')->assertSet('tl_level', 2)->set('tl_level', 5)->call('update')->assertHasErrors('tl_level')->set('tl_level', '3')->call('update')->assertHasNoErrors();
        $this->assertSame(['TL-3', 'TL level: 2 → 3'], [$tara->fresh()->roleName(), AdminActivity::latest('id')->first()->notes()[0]]);
        Livewire::test(Edit::class, ['user' => $tara->fresh()])->set('is_tl', false)->call('update')->assertHasNoErrors();
        $this->assertSame('Member', $tara->fresh()->roleName());
        Livewire::test(Create::class)->set('name', 'Omar Lead')->set('email', 'omar@team.test')->set('password', 'Str0ng-pass-word!')->set('is_tl', true)->set('tl_level', '3')->call('save')->assertHasNoErrors();
        $this->assertSame('TL-3', User::firstWhere('email', 'omar@team.test')->roleName());
        $this->assertSame(['Added Omar Lead as a TL', 'Removed the TL role from Tara Lead'], AdminActivity::latest('id')->take(2)->get()->map->sentence()->all());
        $this->flushSession()->actingAs($this->admin)->get('/users')->assertOk()->assertSee('adds the TOD of the people under them');
    }

    public function test_each_bad_line_says_what_is_wrong(): void
    {
        $this->assertSame([
            'Already a user',
            'Email is not valid',
            'Email is missing',
            'Name must be at least 3 letters',
            'Role must be admin, tl-1, tl-2, tl-3 or member',
            null,
            'Same email as line 7',
            'This is the example from the sample file',
        ], $this->problems(implode("\n", [
            'name,email,role',
            'Old Boss,BOSS@team.test,',
            'Bad Email,not-an-email,',
            'No Email,,',
            'Al,al@team.test,',
            'Odd Role,odd@team.test,super boss',
            'Good One,good@team.test,member',
            'Good Twin,Good@team.test,',
            'Asha Verma,asha@example.com,member',
        ])));
    }

    public function test_files_from_excel_and_other_programs_are_understood(): void
    {
        $expected = ['José Núñez', 'jose@team.test'];
        $files = [
            'other order and columns' => "Phone,E-mail,Full Name\n123,jose@team.test,José Núñez\n",
            'semicolons and BOM'      => "\u{FEFF}name;email\r\nJosé Núñez;jose@team.test\r\n",
            'tabs in UTF-16'          => "\xFF\xFE" . mb_convert_encoding("name\temail\r\nJosé Núñez\tjose@team.test", 'UTF-16LE', 'UTF-8'),
            'old Excel'               => mb_convert_encoding("name,email\nJosé Núñez,jose@team.test", 'Windows-1252', 'UTF-8'),
            'two name columns'        => "First Name,Last Name,Email Address\nJosé,Núñez,jose@team.test\n",
            'empty lines and spaces'  => "\n\n name , email \n\n  José   Núñez , jose@team.test \n,\n",
        ];
        foreach ($files as $kind => $csv) {
            $read = UserCsv::read($csv);
            $this->assertNull($read['error'], $kind);
            $this->assertCount(1, $read['rows'], $kind);
            $this->assertSame($expected, [$read['rows'][0]['name'], $read['rows'][0]['email']], $kind);
            $this->assertNull($read['rows'][0]['problem'], $kind);
        }

        $this->assertSame(['Phone'], UserCsv::read($files['other order and columns'])['ignored']);
        $this->assertSame('Verma, Asha', UserCsv::read("name,email\n\"Verma, Asha\",a@team.test")['rows'][0]['name']);
    }

    public function test_a_file_that_is_not_a_list_of_people_is_refused(): void
    {
        $many = "name,email\n";
        for ($i = 0; $i <= UserCsv::MAX_PEOPLE; $i++) $many .= "Person {$i},p{$i}@team.test\n";

        foreach ([
            'This is not a CSV file'       => "PK\x03\x04\x14\x00\x06\x00 an Excel file",
            'This file is empty'           => "  \n\n",
            'and "email" is missing'       => "name,phone\nAsha Verma,123",
            '"name" and "email" are missing' => "Asha Verma,asha@team.test",
            'no people under them'         => "name,email\n",
            'split it into files of 200'   => $many,
        ] as $message => $csv) {
            $this->assertStringContainsString($message, UserCsv::read($csv)['error'] ?? '', $message);
        }

        $this->page("name,phone\nAsha Verma,123")->assertSee('Download the sample file')->call('import');
        $this->page(str_repeat('a', 1100 * 1024))->assertHasErrors('file')->assertSee('larger than 1 MB');
        $this->assertSame(1, User::count());
    }

    public function test_someone_added_meanwhile_is_not_added_again(): void
    {
        $page = $this->page("name,email\nAsha Verma,asha@team.test\nRavi Nair,ravi@team.test")->assertSee('2 ready to add');
        User::factory()->create(['email' => 'asha@team.test']);

        $page->call('import')->assertSee('1 person added.');
        $this->assertSame(1, User::where('email', 'asha@team.test')->count());
    }

    public function test_downloaded_files_cannot_run_formulas_in_excel(): void
    {
        $csv = UserCsv::write([['=HYPERLINK("x")', '+1', 'Asha']]);
        $this->assertSame("\u{FEFF}\"'=HYPERLINK(\"\"x\"\")\",'+1,Asha\n", $csv);
    }

    public function test_only_admins_can_open_the_page(): void
    {
        $this->actingAs($this->admin)->get('/users/import')->assertOk();
        $this->actingAs(User::factory()->create(['is_admin' => false]))->get('/users/import')->assertRedirect(route('chat.index'));
    }
}
