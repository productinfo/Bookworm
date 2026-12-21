<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserBook;
use App\Models\UserBookNoteVersion;
use App\Services\Library;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LibraryPagesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private int $bookId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::create(['name' => 'Reader', 'email' => 'reader@example.com', 'password' => 'x']);
        $this->actingAs($this->user);

        $stamp = ['created_by' => $this->user->id, 'updated_by' => $this->user->id];
        $typeId = DB::table('book_types')->insertGetId(['name' => 'Novel', 'sort_order' => 1] + $stamp);
        $authors = collect(['Zed Writer', 'Amy Artist'])->map(fn ($name) => DB::table('authors')->insertGetId(['name' => $name] + $stamp));
        $seriesId = DB::table('series')->insertGetId(['name' => 'Saga'] + $stamp);

        // Two authors and two places in a series, which the queries join into four rows.
        $this->bookId = $this->postJson('/json/manage-books', [
            'name' => 'Omnibus',
            'book_type_id' => $typeId,
            'cover_image_url' => null,
            'authors' => [['author_id' => $authors[0]], ['author_id' => $authors[1], 'role' => 'Artist']],
            'series' => [['series_id' => $seriesId, 'index' => 2], ['series_id' => $seriesId, 'index' => 1]],
        ])->assertOk()->json('id');

        $this->postJson("/json/books/{$this->bookId}/add-to-list", ['status' => 'CURRENTLY_READING'])->assertOk();
    }

    private function savedEntry(array $changes = []): array
    {
        return $changes + [
            'status' => 'CURRENTLY_READING',
            'reading_medium' => 'Kindle',
            'notes_type' => 2,
            'notes' => null,
            'rating' => null,
            'started_reading' => '2026-12-21',
            'completed_reading' => null,
        ];
    }

    #[Test]
    public function lists_name_each_author_and_series_place_once()
    {
        $expected = [
            'name' => 'Omnibus',
            'author' => 'Zed Writer, Amy Artist (Artist)',
            'series_info' => [['name' => 'Saga', 'index' => 1], ['name' => 'Saga', 'index' => 2]],
            'series_display_name' => 'Saga #1-2',
            'display_name' => 'Omnibus (Saga #1-2)',
        ];

        $managed = $this->getJson('/json/manage-books')->assertOk()->json('paginator.data.0');
        $listed = $this->getJson('/json/user/books?status=CURRENTLY_READING,READ')->assertOk()->json('paginator.data.0');
        $opened = $this->getJson("/json/books/{$this->bookId}")->assertOk()->json();

        foreach ([$managed, $listed, $opened] as $book) {
            $this->assertEquals($expected, array_intersect_key($book, $expected));
        }
        $this->assertSame('CURRENTLY_READING', $managed['user_status']);
        $this->assertSame($this->bookId, $listed['book_id']);
        $this->assertSame('Omnibus (Saga #1-2)', $listed['book']);
        $this->assertSame('Omnibus (Saga #1-2)', $opened['book']);
    }

    #[Test]
    public function lists_filter_by_status_type_and_text()
    {
        $total = fn ($query) => $this->getJson("/json/user/books?$query")->assertOk()->json('paginator.total');

        $this->assertSame(1, $total('status=CURRENTLY_READING&filter=omni'));
        $this->assertSame(1, $total('status=CURRENTLY_READING&filter=zed'));
        $this->assertSame(0, $total('status=CURRENTLY_READING&filter=nothing'));
        $this->assertSame(0, $total('status=READ'));
        $this->assertSame(0, $total('status=CURRENTLY_READING&book_type=999'));
    }

    #[Test]
    public function saving_the_book_page_keeps_replaced_notes()
    {
        $first = [['date' => '2026-12-21', 'text' => 'Started / résumé']];
        $second = [['date' => '2026-12-21', 'text' => 'Changed']];

        $this->postJson("/json/books/{$this->bookId}", $this->savedEntry(['notes' => $first]))->assertOk();
        $this->assertSame(0, UserBookNoteVersion::count());
        $this->postJson("/json/books/{$this->bookId}", $this->savedEntry(['notes' => $second, 'rating' => 3.5]))->assertOk();

        $this->assertSame([json_encode($first)], UserBookNoteVersion::pluck('notes')->all());
        $opened = $this->getJson("/json/books/{$this->bookId}")->json();
        $this->assertEquals($second, $opened['notes']);
        $this->assertEquals(3.5, $opened['rating']);
        $this->assertSame('21-Dec-2026', $opened['started_reading_display']);
    }

    #[Test]
    public function a_book_goes_on_the_list_together_with_dated_notes()
    {
        UserBook::query()->forceDelete();
        $page = ['status' => 'READ', 'notes_type' => 2, 'notes' => [['date' => '2026-12-21', 'text' => 'Café 1/2']]];

        $this->postJson("/json/books/{$this->bookId}", $page)->assertOk()->assertJson(['notes' => $page['notes']]);

        // Saved again unchanged, from either page, the notes were not replaced.
        $this->postJson("/json/books/{$this->bookId}", $page + ['rating' => 4])->assertOk();
        $row = $this->getJson('/json/user/books?status=READ')->json('paginator.data.0');
        $this->putJson("/json/user/books/{$row['id']}", ['rating' => 5, 'notes' => json_decode($row['notes'], true)] + $row)->assertOk();
        $this->assertSame(0, UserBookNoteVersion::count());
    }

    #[Test]
    public function a_save_from_an_old_copy_of_the_book_page_is_refused()
    {
        $opened = $this->getJson("/json/books/{$this->bookId}")->json('revision');
        $note = [['date' => '2026-12-21', 'text' => 'Added by an AI app']];
        Library::saveUserBook($this->user->id, $this->bookId, ['notes_type' => 2, 'notes' => json_encode($note)]);

        $this->postJson("/json/books/{$this->bookId}", $this->savedEntry(['rating' => 4, 'revision' => $opened]))->assertStatus(409);

        $latest = $this->getJson("/json/books/{$this->bookId}")->json();
        $this->assertSame([$note, null], [$latest['notes'], $latest['rating']]);

        // Each save answers with what the page would load now, so the next one goes through.
        $saved = $this->postJson("/json/books/{$this->bookId}", $this->savedEntry(['notes' => $note, 'rating' => 4, 'revision' => $latest['revision']]))->assertOk();
        $this->assertSame($this->getJson("/json/books/{$this->bookId}")->getContent(), $saved->getContent());
        $this->postJson("/json/books/{$this->bookId}", $this->savedEntry(['notes' => $note, 'rating' => 5, 'revision' => $saved->json('revision')]))->assertOk();
    }

    #[Test]
    public function a_save_from_an_old_row_of_the_list_is_refused()
    {
        $row = fn () => $this->getJson('/json/user/books?status=CURRENTLY_READING')->json('paginator.data.0');
        $old = $row();
        Library::saveUserBook($this->user->id, $this->bookId, ['notes' => 'Added by an AI app']);

        $this->putJson("/json/user/books/{$old['id']}", ['rating' => 4] + $old)->assertStatus(409);
        $this->assertSame(['Added by an AI app', null], [$row()['notes'], $row()['rating']]);

        $this->putJson("/json/user/books/{$old['id']}", ['rating' => 4] + $row())->assertOk();
        $this->assertSame('Added by an AI app', $row()['notes']);
        $this->assertEquals(4, $row()['rating']);
        $this->assertSame($row()['revision'], $this->getJson("/json/books/{$this->bookId}")->json('revision'));

        $this->travel(1)->minutes();
        $this->putJson("/json/user/books/{$old['id']}", $row())->assertOk();
        $this->assertEquals(now()->startOfSecond(), UserBook::sole()->updated_at);
    }

    #[Test]
    public function editing_a_book_replaces_its_authors_and_series()
    {
        $authorId = DB::table('authors')->where('name', 'Zed Writer')->value('id');
        $typeId = DB::table('book_types')->value('id');

        $this->putJson("/json/manage-books/{$this->bookId}", [
            'name' => 'Renamed',
            'book_type_id' => $typeId,
            'authors' => [['author_id' => $authorId]],
            'series' => [],
        ])->assertOk();

        $opened = $this->getJson("/json/books/{$this->bookId}")->json();
        $this->assertSame(['Renamed', 'Zed Writer', []], [$opened['display_name'], $opened['author'], $opened['series_info']]);
    }

    #[Test]
    public function a_repeated_author_is_refused_and_nothing_is_saved()
    {
        $authorId = DB::table('authors')->value('id');

        $this->postJson('/json/manage-books', [
            'name' => 'Twice',
            'book_type_id' => DB::table('book_types')->value('id'),
            'authors' => [['author_id' => $authorId], ['author_id' => $authorId]],
        ])->assertStatus(400)->assertSee('Duplicate author in book');

        $this->assertDatabaseMissing('books', ['name' => 'Twice']);
    }
}
