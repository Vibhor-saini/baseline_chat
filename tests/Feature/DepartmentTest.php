<?php

namespace Tests\Feature;

use App\Livewire\Admin\Teams;
use App\Livewire\Admin\Users\Create;
use App\Livewire\Admin\Users\Edit;
use App\Livewire\Admin\Users\Import;
use App\Livewire\Admin\Users\Index as Users;
use App\Livewire\Chat\Index as Chat;
use App\Livewire\Profile\Panel;
use App\Models\AdminActivity;
use App\Models\Conversation;
use App\Models\User;
use App\Services\UserCsv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

/** Job title and department: filled in by an admin, seen by everyone. */
class DepartmentTest extends TestCase
{
    use RefreshDatabase;

    private User $boss;
    private User $asha;
    private User $ravi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->boss = User::factory()->create(['name' => 'Boss', 'is_admin' => true, 'account_status' => 'active']);
        $this->asha = User::factory()->create(['name' => 'Asha', 'account_status' => 'active', 'job_title' => 'HR Manager', 'department' => 'HR']);
        $this->ravi = User::factory()->create(['name' => 'Ravi', 'account_status' => 'active']);
    }

    public function test_an_admin_fills_it_in_and_the_same_department_keeps_one_spelling(): void
    {
        Livewire::actingAs($this->boss)->test(Create::class)->assertSeeHtml('<option value="HR">')
            ->set('name', 'Meena Joshi')->set('email', 'meena@team.test')->set('password', 'Secret-pass-123')
            ->set('job_title', '  Junior   Recruiter ')->set('department', 'hr')->call('save')->assertHasNoErrors();
        $this->assertSame('Junior Recruiter · HR', User::firstWhere('email', 'meena@team.test')->work());

        $edit = fn () => Livewire::actingAs($this->boss)->test(Edit::class, ['user' => $this->ravi->fresh()]);
        $edit()->set('job_title', 'Developer')->set('department', 'Development')->call('update')->assertHasNoErrors();
        $this->assertSame(['Job title: none → Developer', 'Department: none → Development'], AdminActivity::firstWhere('action', 'user.changed')->notes());
        $edit()->assertSet('job_title', 'Developer')->set('job_title', '')->set('department', ' ')->call('update');
        $this->assertNull($this->ravi->fresh()->work());
        $this->assertNull($this->ravi->fresh()->department);
        $edit()->set('job_title', str_repeat('a', 61))->call('update')->assertHasErrors('job_title');

        Livewire::actingAs($this->boss)->test(Users::class)->assertSee('HR Manager · HR')->set('search', 'recruit')->assertSee('Meena Joshi')->assertDontSee('Asha');
    }

    public function test_people_can_not_change_their_own(): void
    {
        Livewire::actingAs($this->asha)->test(Panel::class)->call('toggle')->assertSee('HR Manager · HR');
        $this->actingAs($this->asha)->patch('/profile', ['name' => 'Asha', 'email' => $this->asha->email, 'job_title' => 'CEO']);
        $this->assertSame('HR Manager', $this->asha->fresh()->job_title);
        $this->actingAs($this->ravi)->get(route('users.edit', $this->ravi))->assertRedirect();   // for admins only
    }

    public function test_others_see_it_and_find_people_by_it(): void
    {
        $this->actingAs($this->ravi)->getJson(route('user.profile-card', $this->asha))->assertJson(['work' => 'HR Manager · HR']);
        $this->getJson(route('user.profile-card', $this->boss))->assertJson(['work' => null]);

        Livewire::actingAs($this->ravi)->test(Chat::class)->set('search', 'manager')->assertSee('Asha')->assertSee('HR Manager · HR')
            ->assertDontSee($this->asha->email);

        Conversation::create(['user_one_id' => $this->ravi->id, 'user_two_id' => $this->asha->id, 'status' => 'accepted', 'last_message_at' => now()]);
        $group = Conversation::create(['is_group' => true, 'name' => 'Office', 'created_by' => $this->ravi->id, 'status' => 'accepted', 'last_message_at' => now()]);
        $group->members()->attach([$this->ravi->id => ['role' => 'admin']]);
        $page = Livewire::actingAs($this->ravi)->test(Chat::class)->call('selectConversation', $group->id)
            ->call('openGroupPanel', 'add')->set('groupSearch', 'manager')->assertSee('HR Manager · HR');

        $group->members()->attach([$this->asha->id => ['role' => 'member']]);
        $page = Livewire::actingAs($this->ravi)->test(Chat::class)->call('selectConversation', $group->id)->call('openGroupPanel')->assertSee('HR Manager · HR')
            ->call('closeGroupPanel')->call('openGroupTaskModal')->assertSee('Asha (HR Manager · HR)');

        Livewire::actingAs($this->boss)->test(Teams::class)->call('openForm')->set('peopleSearch', 'manager')->assertSee('HR Manager · HR')->assertDontSee($this->ravi->email);
    }

    public function test_a_csv_file_can_hold_it(): void
    {
        $csv = "name,email,Designation,Dept,phone\nMeena Joshi,meena@team.test,Designer,design,1\nKabir Rao,kabir@team.test,,Design,2\nNeha Rao,neha@team.test," . str_repeat('a', 61) . ",hr,3\n";
        $this->assertSame(['phone'], UserCsv::read($csv)['ignored']);
        Livewire::actingAs($this->boss)->test(Import::class)->set('file', UploadedFile::fake()->createWithContent('people.csv', $csv))
            ->assertSee('Designer · design')->assertSee('Job title is longer than 60 characters')->call('import')->assertSee('2 people added.');
        $this->assertSame('Designer · design', User::firstWhere('email', 'meena@team.test')->work());
        $this->assertSame('design', User::firstWhere('email', 'kabir@team.test')->work());
    }
}
