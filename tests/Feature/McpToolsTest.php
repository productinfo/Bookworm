<?php

namespace Tests\Feature;

use App\Mcp\BookwormServer;
use App\Mcp\Tools\AddBook;
use App\Mcp\Tools\DeleteNote;
use App\Mcp\Tools\GetBook;
use App\Mcp\Tools\ListBookTypes;
use App\Mcp\Tools\ListMyBooks;
use App\Mcp\Tools\RemoveFromMyList;
use App\Mcp\Tools\SaveNote;
use App\Mcp\Tools\SearchBooks;
use App\Mcp\Tools\UpdateBook;
use App\Mcp\Tools\UpdateMyBook;
use App\Models\Author;
use App\Models\Book;
use App\Models\Series;
use App\Models\User;
use App\Models\UserBook;
use App\Models\UserBookNoteVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class McpToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::create(['name' => 'Reader', 'email' => 'reader@example.com', 'password' => 'x']);
        foreach (['Novel', 'Novel (Audiobook)', 'Manga'] as $i => $name) {
            DB::table('book_types')->insert(['name' => $name, 'sort_order' => $i, 'created_by' => $this->user->id, 'updated_by' => $this->user->id]);
        }
    }

    private function callTool(string $tool, array $arguments = [], ?User $as = null)
    {
        return BookwormServer::actingAs($as ?? $this->user, 'api')->tool($tool, $arguments);
    }

    private function answer(string $tool, array $arguments = [], ?User $as = null): array
    {
        $result = null;
        $this->callTool($tool, $arguments, $as)->assertHasNoErrors()->assertStructuredContent(function ($json) use (&$result) {
            $result = $json->toArray();
            $json->etc();
        });

        return $result;
    }

    private function unsouled(array $changes = []): array
    {
        return $this->answer(AddBook::class, $changes + [
            'title' => 'Unsouled',
            'book_type' => 'novel (audiobook)',
            'authors' => [['name' => 'Will Wight']],
            'series' => [['name' => 'Cradle', 'index' => 1]],
            'status' => 'CURRENTLY_READING',
            'started_reading' => '2026-12-21',
            'reading_medium' => 'Audible',
            'notes_type' => 'date_marked',
        ]);
    }

    #[Test]
    public function adding_a_book_creates_its_author_and_series_and_lists_it()
    {
        $book = $this->unsouled();

        $this->assertSame('Unsouled (Cradle #1)', $book['display_name']);
        $this->assertSame('Novel (Audiobook)', $book['book_type']);
        $this->assertSame([['name' => 'Will Wight', 'role' => null]], $book['authors']);
        $this->assertSame([
            'status' => 'CURRENTLY_READING',
            'started_reading' => '2026-12-21',
            'completed_reading' => null,
            'rating' => null,
            'reading_medium' => 'Audible',
            'notes_type' => 'date_marked',
            'notes' => [], 'revision' => $book['my_entry']['revision'],
        ], $book['my_entry']);
        $this->assertDatabaseHas('series_authors', ['series_id' => Series::sole()->id, 'author_id' => Author::sole()->id]);
        $this->assertDatabaseHas('books', ['name' => 'Unsouled', 'created_by' => $this->user->id]);
    }

    #[Test]
    public function the_next_book_reuses_the_author_and_series_whatever_the_letter_case()
    {
        $this->unsouled();
        $this->unsouled(['title' => 'Soulsmith', 'authors' => [['name' => 'will wight ']], 'series' => [['name' => 'CRADLE', 'index' => 2]]]);

        $this->assertSame([1, 1], [Author::count(), Series::count()]);
    }

    #[Test]
    public function a_series_of_the_same_name_by_someone_else_stays_separate()
    {
        $this->unsouled();
        $this->unsouled(['title' => 'Other', 'authors' => [['name' => 'Someone Else']]]);

        $this->assertSame(2, Series::where('name', 'Cradle')->count());
    }

    #[Test]
    public function a_book_that_exists_is_not_added_twice_unless_asked()
    {
        $id = $this->unsouled()['book_id'];

        $this->callTool(AddBook::class, ['title' => 'unsouled', 'book_type' => 'Novel', 'authors' => [['name' => 'Will Wight'], ['name' => 'New Person']], 'status' => 'READ'])
            ->assertHasErrors()->assertSee("already in Bookworm as book $id");
        $this->assertSame([1, 1], [Book::count(), Author::count()], 'A refused book leaves no new author behind.');

        $this->unsouled(['book_type' => 'Novel', 'allow_duplicate' => true]);
        $this->assertSame(2, Book::count());
    }

    #[Test]
    public function wrong_arguments_are_refused_with_the_way_out()
    {
        $id = $this->unsouled()['book_id'];

        $this->callTool(UpdateMyBook::class, ['book_id' => $id, 'medium' => 'Kindle'])->assertHasErrors()->assertSee(['Unknown argument: medium', 'reading_medium']);
        $this->callTool(UpdateMyBook::class, ['book_id' => $id, 'rating' => 4.5])->assertHasErrors();
        $this->callTool(UpdateMyBook::class, ['book_id' => $id, 'started_reading' => '21-Dec-2026'])->assertHasErrors();
        $this->callTool(UpdateMyBook::class, ['book_id' => $id])->assertHasErrors()->assertSee('Nothing to change');
        $this->callTool(UpdateBook::class, ['book_id' => $id, 'book_type' => 'Novela'])->assertHasErrors()->assertSee('Novel, Novel (Audiobook), Manga');
        $this->callTool(GetBook::class, ['book_id' => 999])->assertHasErrors()->assertSee('search_books');
        $this->callTool(UpdateBook::class, ['book_id' => $id, 'authors' => [['name' => 'Will Wight', 'rol' => 'Narrator']]])->assertHasErrors()->assertSee(['Unknown argument: rol', 'name, role']);
        $this->callTool(UpdateBook::class, ['book_id' => $id, 'authors' => ['Will Wight']])->assertHasErrors();
        $this->callTool(UpdateMyBook::class, ['book_id' => $id, 'status' => ''])->assertHasErrors()->assertSee('status is invalid');
        $this->callTool(UpdateMyBook::class, ['book_id' => $id, 'notes_type' => ''])->assertHasErrors()->assertSee('notes type is invalid');
        $this->assertSame(['Audible', 'CURRENTLY_READING'], [UserBook::sole()->reading_medium, UserBook::sole()->status]);
    }

    #[Test]
    public function updating_an_entry_changes_only_the_given_fields_and_null_clears()
    {
        $id = $this->unsouled()['book_id'];

        $entry = $this->answer(UpdateMyBook::class, ['book_id' => $id, 'status' => 'READ', 'rating' => 3.5, 'completed_reading' => '2027-01-02'])['my_entry'];
        $this->assertEquals(['READ', 3.5, '2026-12-21', 'Audible'], [$entry['status'], $entry['rating'], $entry['started_reading'], $entry['reading_medium']]);

        $entry = $this->answer(UpdateMyBook::class, ['book_id' => $id, 'rating' => null])['my_entry'];
        $this->assertNull($entry['rating']);
        $this->assertSame('2027-01-02', $entry['completed_reading']);

        $this->assertEquals(0, $this->answer(UpdateMyBook::class, ['book_id' => $id, 'rating' => 0])['my_entry']['rating']);

        // Empty text clears, as it does on the pages.
        $entry = $this->answer(UpdateMyBook::class, ['book_id' => $id, 'rating' => '', 'completed_reading' => ''])['my_entry'];
        $this->assertSame([null, null, '2026-12-21'], [$entry['rating'], $entry['completed_reading'], $entry['started_reading']]);
    }

    #[Test]
    public function each_user_has_their_own_entry()
    {
        $id = $this->unsouled()['book_id'];
        $other = User::create(['name' => 'Other', 'email' => 'other@example.com', 'password' => 'x']);

        $this->assertNull($this->answer(GetBook::class, ['book_id' => $id], $other)['my_entry']);
        $this->assertNull($this->answer(SearchBooks::class, ['query' => 'unsouled'], $other)['books'][0]['my_status']);
        $this->callTool(SaveNote::class, ['book_id' => $id, 'date' => '2026-12-21', 'text' => 'x'], $other)->assertHasErrors()->assertSee('not on the user');
        $this->callTool(UpdateMyBook::class, ['book_id' => $id, 'rating' => 1], $other)->assertHasErrors()->assertSee('Give a status');
        $this->callTool(RemoveFromMyList::class, ['book_id' => $id], $other)->assertHasErrors();

        $this->assertSame('TO_READ', $this->answer(UpdateMyBook::class, ['book_id' => $id, 'status' => 'TO_READ'], $other)['my_entry']['status']);
        $this->assertSame('CURRENTLY_READING', $this->answer(GetBook::class, ['book_id' => $id])['my_entry']['status']);
    }

    #[Test]
    public function notes_are_kept_per_date_oldest_first_and_word_for_word()
    {
        $id = $this->unsouled()['book_id'];
        $revision = fn () => ['revision' => $this->answer(GetBook::class, ['book_id' => $id])['my_entry']['revision']];
        $save = fn ($date, $text, $more = []) => $this->answer(SaveNote::class, ['book_id' => $id, 'date' => $date, 'text' => $text] + $more)['my_entry']['notes'];

        $save('2026-12-22', "Page 9\nlol ;-; \"quote\" résumé 😀");
        $save('2026-12-21', 'Earlier');
        $notes = $save('2026-12-22', 'Page 12');

        $this->assertSame([
            ['date' => '2026-12-21', 'text' => 'Earlier'],
            ['date' => '2026-12-22', 'text' => "Page 9\nlol ;-; \"quote\" résumé 😀\n\nPage 12"],
        ], $notes);

        $this->assertSame('New', $save('2026-12-21', 'New', ['mode' => 'replace'] + $revision())[0]['text']);
        $this->callTool(SaveNote::class, ['book_id' => $id, 'date' => '2026-12-30', 'text' => 'x', 'mode' => 'replace'])->assertHasErrors()->assertSee('no note for 2026-12-30');
        $this->assertStringContainsString('Earlier', UserBookNoteVersion::orderByDesc('id')->value('notes'));

        // The page reads the same notes.
        $this->assertSame(['New', $notes[1]['text']], array_column($this->actingAs($this->user, 'web')->getJson("/json/books/$id")->json('notes'), 'text'));

        $left = $this->answer(DeleteNote::class, ['book_id' => $id, 'date' => '2026-12-21'] + $revision())['my_entry']['notes'];
        $this->assertSame(['2026-12-22'], array_column($left, 'date'));
        $this->callTool(DeleteNote::class, ['book_id' => $id, 'date' => '2026-12-21'])->assertHasErrors();
    }

    #[Test]
    public function a_note_the_page_left_empty_is_filled_in()
    {
        $id = $this->unsouled()['book_id'];
        $this->actingAs($this->user, 'web')->postJson("/json/books/$id", ['status' => 'READ', 'notes_type' => 2, 'notes' => [['date' => '2026-12-21', 'text' => '']]])->assertOk();

        set_error_handler(fn ($level, $message) => throw new \ErrorException($message), E_DEPRECATED);
        try {
            $notes = $this->answer(SaveNote::class, ['book_id' => $id, 'date' => '2026-12-21', 'text' => 'First words'])['my_entry']['notes'];
        } finally {
            restore_error_handler();
        }

        $this->assertSame([['date' => '2026-12-21', 'text' => 'First words']], $notes);
    }

    #[Test]
    public function notes_changed_after_the_app_read_them_are_not_replaced_or_deleted()
    {
        $plain = $this->unsouled(['notes_type' => 'plain'])['book_id'];
        $dated = $this->unsouled(['title' => 'Soulsmith'])['book_id'];
        $read = [
            $plain => $this->answer(UpdateMyBook::class, ['book_id' => $plain, 'plain_notes' => 'Old'])['my_entry']['revision'],
            $dated => $this->answer(SaveNote::class, ['book_id' => $dated, 'date' => '2026-12-21', 'text' => 'Old'])['my_entry']['revision'],
        ];
        $this->actingAs($this->user, 'web');
        $this->postJson("/json/books/$plain", ['status' => 'READ', 'notes_type' => 1, 'notes' => 'By hand'])->assertOk();
        $this->postJson("/json/books/$dated", ['status' => 'READ', 'notes_type' => 2, 'notes' => [['date' => '2026-12-21', 'text' => 'By hand']]])->assertOk();

        foreach ([
            [UpdateMyBook::class, ['book_id' => $plain, 'plain_notes' => 'From the app']],
            [SaveNote::class, ['book_id' => $dated, 'date' => '2026-12-21', 'text' => 'From the app', 'mode' => 'replace']],
            [DeleteNote::class, ['book_id' => $dated, 'date' => '2026-12-21']],
        ] as [$tool, $arguments]) {
            $this->callTool($tool, $arguments)->assertHasErrors()->assertSee('pass the revision');
            $this->callTool($tool, $arguments + ['revision' => $read[$arguments['book_id']]])->assertHasErrors()->assertSee('Read it again');
        }

        $this->assertSame(['By hand', '[{"date":"2026-12-21","text":"By hand"}]'], UserBook::orderBy('id')->pluck('notes')->all());

        // With its only note gone, an entry has nothing to lose.
        $empty = $this->unsouled(['title' => 'Blackflame'])['book_id'];
        $saved = $this->answer(SaveNote::class, ['book_id' => $empty, 'date' => '2026-12-21', 'text' => 'x'])['my_entry']['revision'];
        $this->answer(DeleteNote::class, ['book_id' => $empty, 'date' => '2026-12-21', 'revision' => $saved]);
        $this->answer(UpdateMyBook::class, ['book_id' => $empty, 'notes_type' => 'plain', 'plain_notes' => 'One text']);

        // Adding to a note and changing anything else loses nothing, so neither needs it.
        $this->answer(SaveNote::class, ['book_id' => $dated, 'date' => '2026-12-21', 'text' => 'More']);
        $this->answer(UpdateMyBook::class, ['book_id' => $plain, 'rating' => 4]);
    }

    #[Test]
    public function several_notes_on_one_date_are_not_guessed_between()
    {
        $id = $this->unsouled()['book_id'];
        UserBook::query()->update(['notes' => json_encode([['date' => '2026-12-21', 'text' => 'a'], ['date' => '2026-12-21', 'text' => 'b']])]);

        $this->callTool(DeleteNote::class, ['book_id' => $id, 'date' => '2026-12-21'])->assertHasErrors()->assertSee('several notes');
        $notes = $this->answer(SaveNote::class, ['book_id' => $id, 'date' => '2026-12-21', 'text' => 'c'])['my_entry']['notes'];
        $this->assertSame(['a', "b\n\nc"], array_column($notes, 'text'));
    }

    #[Test]
    public function plain_notes_are_never_turned_into_dated_ones()
    {
        $id = $this->unsouled(['notes_type' => 'plain'])['book_id'];
        $this->assertSame('One text', $this->answer(UpdateMyBook::class, ['book_id' => $id, 'plain_notes' => 'One text'])['my_entry']['notes']);

        $this->callTool(SaveNote::class, ['book_id' => $id, 'date' => '2026-12-21', 'text' => 'x'])->assertHasErrors()->assertSee('plain_notes');
        $this->callTool(UpdateMyBook::class, ['book_id' => $id, 'notes_type' => 'date_marked'])->assertHasErrors()->assertSee('would lose them');

        // Clearing the notes and changing the type in one call would hide that they are lost.
        $this->callTool(UpdateMyBook::class, ['book_id' => $id, 'notes_type' => 'date_marked', 'plain_notes' => null])->assertHasErrors();
        $this->assertSame('One text', UserBook::sole()->notes);

        $this->answer(UpdateMyBook::class, ['book_id' => $id, 'plain_notes' => null, 'revision' => $this->answer(GetBook::class, ['book_id' => $id])['my_entry']['revision']]);
        $this->assertSame('date_marked', $this->answer(SaveNote::class, ['book_id' => $id, 'date' => '2026-12-21', 'text' => 'x'])['my_entry']['notes_type']);
    }

    #[Test]
    public function correcting_a_book_keeps_what_is_not_given()
    {
        $id = $this->unsouled(['series' => []])['book_id'];

        $book = $this->answer(UpdateBook::class, ['book_id' => $id, 'series' => [['name' => 'Cradle', 'index' => 1]]]);
        $this->assertSame(['Unsouled (Cradle #1)', 'Will Wight'], [$book['display_name'], $book['authors'][0]['name']]);

        $book = $this->answer(UpdateBook::class, ['book_id' => $id, 'title' => 'Unsouled!', 'authors' => [['name' => 'Travis Baldree', 'role' => 'Narrator']]]);
        $this->assertSame('Unsouled! (Cradle #1)', $book['display_name']);
        $this->assertSame([['name' => 'Travis Baldree', 'role' => 'Narrator']], $book['authors']);

        $this->assertSame([], $this->answer(UpdateBook::class, ['book_id' => $id, 'series' => []])['series']);
    }

    #[Test]
    public function correcting_the_author_keeps_the_book_in_its_series()
    {
        $wrong = ['authors' => [['name' => 'Wil Wight']]];
        $id = $this->unsouled($wrong)['book_id'];
        $this->unsouled($wrong + ['title' => 'Soulsmith', 'series' => [['name' => 'Cradle', 'index' => 2]]]);

        $this->answer(UpdateBook::class, ['book_id' => $id, 'authors' => [['name' => 'Will Wight']], 'series' => [['name' => 'cradle', 'index' => 1]]]);

        $this->assertSame(2, DB::table('book_series')->where('series_id', Series::sole()->id)->count());
    }

    #[Test]
    public function a_book_always_keeps_an_author()
    {
        $id = $this->unsouled()['book_id'];
        $this->callTool(UpdateBook::class, ['book_id' => $id, 'authors' => []])->assertHasErrors()->assertSee('authors');
    }

    #[Test]
    public function search_needs_every_word_in_any_order_and_shows_every_author()
    {
        $this->unsouled(['authors' => [['name' => 'Will Wight'], ['name' => 'Travis Baldree', 'role' => 'Narrator']]]);
        $this->unsouled(['title' => '100% Match', 'authors' => [['name' => 'Someone']], 'series' => []]);
        $titles = fn ($query) => array_column($this->answer(SearchBooks::class, ['query' => $query])['books'], 'display_name');

        $this->assertSame(['Unsouled (Cradle #1)'], $titles('wight CRADLE unsou'));
        $this->assertSame([], $titles('wight dune'));
        $this->assertSame(['100% Match'], $titles('%'));
        $this->assertSame('Will Wight, Travis Baldree (Narrator)', $this->answer(SearchBooks::class, ['query' => 'baldree'])['books'][0]['author']);
    }

    #[Test]
    public function the_list_filters_pages_and_leaves_notes_out()
    {
        $id = $this->unsouled()['book_id'];
        $this->unsouled(['title' => 'Soulsmith', 'status' => 'READ', 'book_type' => 'Novel', 'completed_reading' => '2026-01-01']);
        $this->unsouled(['title' => 'Later', 'status' => 'TO_READ']);
        $this->answer(SaveNote::class, ['book_id' => $id, 'date' => '2026-12-21', 'text' => 'secret words']);

        $list = $this->answer(ListMyBooks::class);
        $this->assertSame(['Unsouled (Cradle #1)', 'Soulsmith (Cradle #1)'], array_column($list['books'], 'display_name'));
        $this->assertSame([true, false], array_column($list['books'], 'has_notes'));
        $this->assertStringNotContainsString('secret', json_encode($list));
        $this->assertSame(1, $this->answer(ListMyBooks::class, ['status' => ['TO_READ']])['total']);
        $this->assertSame(1, $this->answer(ListMyBooks::class, ['book_type' => 'novel'])['total']);
        $secondPage = $this->answer(ListMyBooks::class, ['page' => 2]);
        $this->assertSame([[], 2, 1], [$secondPage['books'], $secondPage['total'], $secondPage['pages']]);
        $this->assertSame(['Novel', 'Novel (Audiobook)', 'Manga'], $this->answer(ListBookTypes::class)['book_types']);
    }

    #[Test]
    public function pages_of_the_list_neither_repeat_nor_skip_books_added_together()
    {
        $id = $this->unsouled()['book_id'];
        $now = now();
        $books = array_map(fn ($n) => ['name' => "Book $n", 'book_type_id' => Book::find($id)->book_type_id, 'created_by' => $this->user->id, 'updated_by' => $this->user->id], range(1, 120));
        DB::table('books')->insert($books);
        DB::table('user_books')->insert(DB::table('books')->where('id', '!=', $id)->pluck('id')->map(fn ($bookId) => ['user_id' => $this->user->id, 'book_id' => $bookId, 'status' => 'TO_READ', 'created_at' => $now, 'updated_at' => $now])->all());

        $seen = array_merge(...array_map(fn ($page) => array_column($this->answer(ListMyBooks::class, ['status' => ['TO_READ'], 'page' => $page])['books'], 'book_id'), [1, 2, 3]));

        $this->assertSame(DB::table('user_books')->where('status', 'TO_READ')->orderByDesc('id')->pluck('book_id')->all(), $seen);
    }

    #[Test]
    public function removing_moves_only_the_users_entry_to_the_recycle_bin_and_answers_what_it_held()
    {
        $id = $this->unsouled()['book_id'];
        $this->answer(SaveNote::class, ['book_id' => $id, 'date' => '2026-12-21', 'text' => 'kept in the answer']);

        $removed = $this->answer(RemoveFromMyList::class, ['book_id' => $id])['removed'];

        $this->assertSame('kept in the answer', $removed['my_entry']['notes'][0]['text']);
        $this->assertSame([1, 0, 1], [Book::count(), UserBook::count(), UserBook::onlyTrashed()->count()]);
        $this->assertNull($this->answer(GetBook::class, ['book_id' => $id])['my_entry']);
        $this->assertNull($this->answer(SearchBooks::class, ['query' => 'unsouled'])['books'][0]['my_status']);
        $this->assertSame(0, $this->answer(ListMyBooks::class)['total']);

        // Added again, it starts afresh and the removed notes stay in the bin.
        $this->assertSame([], $this->answer(UpdateMyBook::class, ['book_id' => $id, 'status' => 'TO_READ', 'notes_type' => 'date_marked'])['my_entry']['notes']);
        $this->assertStringContainsString('kept in the answer', UserBook::onlyTrashed()->value('notes'));
    }
}
