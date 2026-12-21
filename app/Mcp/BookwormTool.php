<?php

namespace App\Mcp;

use App\Models\Author;
use App\Models\Book;
use App\Models\BookAuthor;
use App\Models\BookSeries;
use App\Models\BookType;
use App\Models\Series;
use App\Models\SeriesAuthor;
use App\Models\UserBook;
use App\Services\Library;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tool;

abstract class BookwormTool extends Tool
{
    public const STATUSES = ['TO_READ', 'CURRENTLY_READING', 'READ', 'ABANDONED'];

    // The choices the pages offer (resources/scripts/sharedData.js).
    public const RATINGS = [0, 1, 2, 3, 3.5, 4, 5];

    public const NOTES_TYPES = ['plain' => 1, 'date_marked' => 2];

    protected const PER_PAGE = 50;

    protected const ENTRY_FIELDS = ['status', 'started_reading', 'completed_reading', 'rating', 'reading_medium'];

    protected function userId(): int
    {
        return Auth::id();
    }

    protected function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    /**
     * Validates the arguments. A name the tool does not know is refused rather than ignored, so a typo never looks saved.
     * Empty text counts as null, as it does on the pages, since most rules let it through.
     */
    protected function arguments(Request $request, array $rules): array
    {
        $arguments = $request->all();
        array_walk_recursive($arguments, function (&$value) {
            if (is_string($value) && trim($value) === '') {
                $value = null;
            }
        });

        $this->refuseUnknown($arguments, array_filter(array_keys($rules), fn ($name) => !str_contains($name, '.')), 'This tool');

        foreach (['authors', 'series'] as $list) {
            $known = array_map(fn ($name) => Str::after($name, "$list.*."), array_filter(array_keys($rules), fn ($name) => str_starts_with($name, "$list.*.")));

            foreach ($known && is_array($arguments[$list] ?? null) ? $arguments[$list] : [] as $item) {
                $this->refuseUnknown(is_array($item) ? $item : [], $known, "Each of $list");
            }
        }

        return Validator::validate($arguments, $rules);
    }

    private function refuseUnknown(array $given, array $known, string $where): void
    {
        if ($unknown = array_diff(array_keys($given), $known)) {
            $this->fail((string) reset($unknown), 'Unknown argument: ' . implode(', ', $unknown) . ". $where takes: " . implode(', ', $known) . '.');
        }
    }

    protected function entryRules(): array
    {
        return [
            'started_reading' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'completed_reading' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'rating' => ['sometimes', 'nullable', 'numeric', Rule::in(self::RATINGS)],
            'reading_medium' => ['sometimes', 'nullable', 'string', 'max:255'],
            'notes_type' => ['sometimes', Rule::in(array_keys(self::NOTES_TYPES))],
        ];
    }

    protected function entrySchema(JsonSchema $schema): array
    {
        return [
            'started_reading' => $schema->string()->nullable()->description('Date started, YYYY-MM-DD.'),
            'completed_reading' => $schema->string()->nullable()->description('Date finished, YYYY-MM-DD.'),
            'rating' => $schema->number()->nullable()->description('Out of 5. One of ' . implode(', ', self::RATINGS) . '.'),
            'reading_medium' => $schema->string()->nullable()->description('How it is read, such as Paperback, Kindle or Audible.'),
            'notes_type' => $schema->string()->enum(array_keys(self::NOTES_TYPES))
                ->description('date_marked keeps one note per date, added with save_note. plain is a single text. Can only change while there are no notes.'),
        ];
    }

    protected function bookRules(): array
    {
        return [
            'authors.*.name' => ['required', 'string', 'max:255'],
            'authors.*.role' => ['nullable', 'string', 'max:255'],
            'series' => ['sometimes', 'array'],
            'series.*.name' => ['required', 'string', 'max:255'],
            'series.*.index' => ['required', 'numeric'],
            'cover_image_url' => ['sometimes', 'nullable', 'url:http,https', 'max:255'],
        ];
    }

    protected function bookSchema(JsonSchema $schema): array
    {
        return [
            'authors' => $schema->array()->items($schema->object([
                'name' => $schema->string()->required(),
                'role' => $schema->string()->nullable()->description('Only for a part other than writing it alone, such as Artist or Translator.'),
            ]))->description('In the order to show them. One that does not exist yet is created.'),
            'series' => $schema->array()->items($schema->object([
                'name' => $schema->string()->required(),
                'index' => $schema->number()->required()->description('Its number in the series.'),
            ]))->description('An existing series of that name is used when the book is already in it, when they share an author, or when it has no author yet. Otherwise a new one is created.'),
            'cover_image_url' => $schema->string()->nullable()->description('Address of a cover image.'),
        ];
    }

    protected function requireBook(int $bookId): Book
    {
        return Book::find($bookId) ?? $this->fail('book_id', "There is no book $bookId. Find it with search_books.");
    }

    /** The user's entry, locked until the transaction ends so notes saved at the same time are not lost. */
    protected function requireEntry(int $bookId): UserBook
    {
        $book = $this->requireBook($bookId);

        return UserBook::where('user_id', $this->userId())->where('book_id', $bookId)->lockForUpdate()->first()
            ?? $this->fail('book_id', "\"{$book->name}\" is not on the user's list. Add it with update_my_book.");
    }

    /** Refuses to replace or delete notes that changed after the app read them. */
    protected function requireLatest(UserBook $entry, ?string $revision): void
    {
        if ($revision !== Library::revision($entry->getAttributes())) {
            $this->fail('revision', $revision === null
                ? 'This changes notes that are already there. Read them with get_book and pass the revision of my_entry.'
                : 'The entry changed after that revision. Read it again with get_book, and keep what the user wrote since.');
        }
    }

    /** The entry's notes as date and text pairs, refusing an entry kept as a single text. */
    protected function dateMarkedNotes(UserBook $entry, bool $orEmpty = false): array
    {
        if ($entry->notes_type !== self::NOTES_TYPES['date_marked'] && !($orEmpty && in_array($entry->notes, [null, ''], true))) {
            $this->fail('book_id', 'The notes of this entry are one plain text. Change them with plain_notes in update_my_book.');
        }

        return json_decode($entry->notes ?? '', true) ?? [];
    }

    /** The positions of a date's notes. The pages allow several for one date. */
    protected function notesOn(array $notes, string $date): array
    {
        return array_keys(array_column($notes, 'date'), $date, true);
    }

    protected function onlyNoteOn(array $notes, string $date): int
    {
        $found = $this->notesOn($notes, $date);

        return match (count($found)) {
            1 => $found[0],
            0 => $this->fail('date', "There is no note for $date."),
            default => $this->fail('date', "There are several notes for $date. Change them on the book's page in Bookworm."),
        };
    }

    protected function bookTypeId(string $name): int
    {
        return $this->byName(BookType::query(), $name)->value('id')
            ?? $this->fail('book_type', 'Unknown book type. Use one of: ' . BookType::orderBy('sort_order')->pluck('name')->implode(', ') . '.');
    }

    private function byName(Builder $query, string $name): Builder
    {
        return $query->whereRaw('LOWER(name) = LOWER(?)', [trim($name)])->orderBy('id');
    }

    /** Turns author names into what Library saves, creating the missing ones. */
    protected function resolveAuthors(array $authors): array
    {
        Library::oneAtATime();

        $resolved = array_map(fn ($author) => [
            'author_id' => $this->byName(Author::query(), $author['name'])->value('id')
                ?? Author::create(['name' => trim($author['name'])])->id,
            'role' => $author['role'] ?? null,
        ], $authors);

        if (count(array_unique(array_column($resolved, 'author_id'))) < count($resolved)) {
            $this->fail('authors', 'The same author is listed twice.');
        }

        return $resolved;
    }

    /**
     * Turns series names into what Library saves. A series of the same name by someone else is not reused,
     * unless the book is already in it, so correcting an author does not move the book out of its series.
     */
    protected function resolveSeries(array $series, array $authorIds, array $currentSeriesIds = []): array
    {
        Library::oneAtATime();

        $resolved = array_map(function ($place) use ($authorIds, $currentSeriesIds) {
            $matches = $this->byName(Series::query(), $place['name'])->get();
            $id = ($matches->whereIn('id', $currentSeriesIds)->first() ?? $matches->first(function ($match) use ($authorIds) {
                $matchAuthorIds = SeriesAuthor::where('series_id', $match->id)->pluck('author_id')
                    ->merge(BookAuthor::whereIn('book_id', BookSeries::where('series_id', $match->id)->select('book_id'))->pluck('author_id'));

                return $matchAuthorIds->isEmpty() || $matchAuthorIds->intersect($authorIds)->isNotEmpty();
            }))?->id;

            if (!$id) {
                $id = Series::create(['name' => trim($place['name'])])->id;

                foreach ($authorIds as $authorId) {
                    SeriesAuthor::create(['series_id' => $id, 'author_id' => $authorId]);
                }
            }

            return ['series_id' => $id, 'index' => (float) $place['index']];
        }, $series);

        if (count(array_unique($resolved, SORT_REGULAR)) < count($resolved)) {
            $this->fail('series', 'The same place in a series is listed twice.');
        }

        return $resolved;
    }

    /** Keeps the books where every word is in the title, an author or a series. */
    protected function matching(Builder $query, ?string $text): Builder
    {
        foreach (Str::of($text ?? '')->squish()->explode(' ')->filter(fn ($word) => $word !== '') as $word) {
            $like = '%' . addcslashes($word, '\\%_') . '%';

            $query->where(fn ($where) => $where
                ->where('books.name', 'ilike', $like)
                ->orWhereIn('books.id', BookAuthor::join('authors', 'authors.id', 'book_authors.author_id')->where('authors.name', 'ilike', $like)->select('book_id'))
                ->orWhereIn('books.id', BookSeries::join('series', 'series.id', 'book_series.series_id')->where('series.name', 'ilike', $like)->select('book_id')));
        }

        return $query;
    }

    protected function page(Builder $query, int $page, callable $row): array
    {
        $found = $query->paginate(self::PER_PAGE, ['*'], 'page', $page);

        return [
            'books' => array_map(fn ($book) => $row(Library::present($book)), $found->items()),
            'total' => $found->total(),
            'page' => $page,
            'pages' => $found->lastPage(),
        ];
    }

    protected function entry($book): array
    {
        return [
            'status' => $book->status,
            'started_reading' => $book->started_reading,
            'completed_reading' => $book->completed_reading,
            'rating' => $book->rating === null ? null : (float) $book->rating,
            'reading_medium' => $book->reading_medium,
            'notes_type' => array_search($book->notes_type, self::NOTES_TYPES),
        ];
    }

    /** What the tools answer about one book, read back after any change. */
    protected function details(int $bookId): array
    {
        $book = Library::book($this->userId(), $bookId);

        return [
            'book_id' => $bookId,
            'title' => $book->name,
            'display_name' => $book->display_name,
            'book_type' => $book->book_type,
            'authors' => BookAuthor::where('book_id', $bookId)->join('authors', 'authors.id', 'book_authors.author_id')
                ->orderBy('book_authors.id')->get(['authors.name', 'book_authors.role'])->toArray(),
            'series' => $book->series_info,
            'cover_image_url' => $book->cover_image_url,
            'url' => url('/') . "/#/book/$bookId",
            'my_entry' => $book->status ? $this->entry($book) + ['notes' => $book->notes, 'revision' => $book->revision] : null,
        ];
    }
}
