<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\User;
use App\Models\UserBook;
use App\Models\UserBookNoteVersion;
use App\Services\Library;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RecycleBinTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private int $bookId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::create(['name' => 'Reader', 'email' => 'reader@example.com', 'password' => 'x']);
        $this->actingAs($this->user);

        $typeId = DB::table('book_types')->insertGetId(['name' => 'Novel', 'created_by' => $this->user->id, 'updated_by' => $this->user->id]);
        $this->bookId = Library::createBook(['name' => 'Unsouled', 'book_type_id' => $typeId], [['author_id' => Author::create(['name' => 'Will Wight'])->id]], []);

        Library::saveUserBook($this->user->id, $this->bookId, ['status' => 'READ', 'rating' => 4, 'notes' => 'First']);
        Library::saveUserBook($this->user->id, $this->bookId, ['notes' => 'Second']);
    }

    private function remove(): int
    {
        $id = UserBook::where('user_id', $this->user->id)->sole()->id;
        $this->deleteJson("/json/user/books/$id")->assertOk();

        return $id;
    }

    #[Test]
    public function a_removed_book_is_off_every_list_and_in_the_bin()
    {
        $id = $this->remove();

        $this->getJson('/json/user/books?status=READ')->assertJsonPath('paginator.total', 0);
        $this->getJson('/json/manage-books')->assertJsonPath('paginator.data.0.user_status', null);
        $this->getJson('/json/search/books?q=unsouled')->assertJsonPath('0.user_status', null);
        $this->getJson("/json/books/{$this->bookId}")->assertOk()->assertJson(['status' => null, 'notes' => null, 'rating' => null]);

        $bin = $this->getJson('/json/recycle-bin')->assertOk()->assertJsonCount(1)->json(0);
        $this->assertSame([$id, 'Unsouled', 'Will Wight', 'READ', true], [$bin['id'], $bin['book'], $bin['author'], $bin['status'], $bin['has_notes']]);
        $this->assertNotNull($bin['deleted_at']);
    }

    #[Test]
    public function restoring_brings_back_the_entry_and_its_older_notes()
    {
        $id = $this->remove();
        $this->postJson("/json/recycle-bin/$id/restore")->assertOk();

        $this->getJson("/json/books/{$this->bookId}")->assertJson(['status' => 'READ', 'notes' => 'Second', 'rating' => 4]);
        $this->assertSame(['First'], UserBookNoteVersion::where('user_book_id', $id)->pluck('notes')->all());
        $this->getJson('/json/recycle-bin')->assertJsonCount(0);
        $this->postJson("/json/recycle-bin/$id/restore")->assertNotFound();
    }

    #[Test]
    public function a_book_added_again_starts_afresh_and_blocks_restoring_the_old_one()
    {
        $old = $this->remove();
        $this->postJson("/json/books/{$this->bookId}/add-to-list", ['status' => 'TO_READ'])->assertOk();
        $this->getJson("/json/books/{$this->bookId}")->assertJson(['status' => 'TO_READ', 'notes' => null]);

        $this->postJson("/json/recycle-bin/$old/restore")->assertStatus(409)->assertSee('on your list again');
        $this->getJson("/json/books/{$this->bookId}")->assertJson(['status' => 'TO_READ', 'notes' => null]);

        $this->remove();
        $this->getJson('/json/recycle-bin')->assertJsonCount(2);
        $this->postJson("/json/recycle-bin/$old/restore")->assertOk();
        $this->getJson("/json/books/{$this->bookId}")->assertJson(['status' => 'READ', 'notes' => 'Second']);
    }

    #[Test]
    public function deleting_for_good_works_only_from_the_bin_and_takes_the_older_notes()
    {
        $onList = UserBook::sole()->id;
        $this->deleteJson("/json/recycle-bin/$onList")->assertNotFound();
        $this->deleteJson('/json/recycle-bin', ['ids' => [$onList]])->assertOk();
        $this->assertSame(1, UserBook::count(), 'Emptying the bin leaves the list alone.');

        $this->remove();
        $this->deleteJson("/json/manage-books/{$this->bookId}")->assertStatus(500)->assertSee('Recycle Bin');
        $this->getJson("/json/books/{$this->bookId}")->assertJson(['author' => 'Will Wight']);

        $this->deleteJson("/json/recycle-bin/$onList")->assertOk();
        $this->assertSame([0, 0], [UserBook::withTrashed()->count(), UserBookNoteVersion::count()]);
        $this->deleteJson("/json/manage-books/{$this->bookId}")->assertOk();
    }

    #[Test]
    public function each_user_has_their_own_bin()
    {
        $id = $this->remove();
        $other = User::create(['name' => 'Other', 'email' => 'other@example.com', 'password' => 'x']);

        $this->actingAs($other);
        $this->getJson('/json/recycle-bin')->assertJsonCount(0);
        $this->postJson("/json/recycle-bin/$id/restore")->assertNotFound();
        $this->deleteJson("/json/recycle-bin/$id")->assertNotFound();
        $this->deleteJson('/json/recycle-bin', ['ids' => [$id]])->assertOk();

        $this->actingAs($this->user)->getJson('/json/recycle-bin')->assertJsonCount(1);
    }

    #[Test]
    public function emptying_leaves_what_came_in_after_the_page_was_shown()
    {
        $shown = $this->remove();
        $this->postJson("/json/books/{$this->bookId}/add-to-list", ['status' => 'TO_READ'])->assertOk();
        $since = $this->remove();

        $this->deleteJson('/json/recycle-bin')->assertStatus(422);
        $this->deleteJson('/json/recycle-bin', ['ids' => [$shown]])->assertOk();
        $this->assertSame([$since], array_column($this->getJson('/json/recycle-bin')->json(), 'id'));
    }
}
