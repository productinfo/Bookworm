<?php

namespace App\Services;

use App\Classes\Formatter;
use App\Models\Author;
use App\Models\Book;
use App\Models\BookAuthor;
use App\Models\BookSeries;
use App\Models\UserBook;
use App\Models\UserBookNoteVersion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Reading and saving books, shared by the web pages and the MCP tools so both
 * follow the same rules.
 */
class Library
{
    private const SERIES_INFO = "
        CASE
            WHEN COUNT(book_series.series_id) > 0 THEN
                json_agg(
                    json_build_object(
                        'name', series.name,
                        'index', book_series.index
                    )
                ) FILTER (WHERE series.name IS NOT NULL)
            ELSE '[]'::json
        END as series_info";

    private const AUTHOR = "
        string_agg(
            concat(
                authors.name,
                CASE WHEN book_authors.role IS NOT NULL THEN CONCAT(' (', book_authors.role, ')') ELSE '' END
            ),
            ', '
            ORDER BY book_authors.id
        ) as author";

    private const ENTRY_COLUMNS = ['status', 'started_reading', 'completed_reading', 'rating', 'notes', 'notes_type', 'reading_medium'];

    /** Changes whenever a user's entry does. A page sends back the one it loaded, so a save from an old copy can be refused. */
    public static function revision(array $entry): string
    {
        return md5(json_encode(array_map(fn ($column) => $entry[$column] ?? null, self::ENTRY_COLUMNS)));
    }

    /** Every book, with where it stands on this user's list. */
    public static function books(int $userId): Builder
    {
        return self::joinDetails(
            Book::selectRaw('
                books.id,
                books.name,
                books.book_type_id,
                book_types.name as book_type,
                books.cover_image_url,
                MIN(book_series.series_id) as series_id,
                ' . self::SERIES_INFO . ',
                ' . self::AUTHOR . ',
                (SELECT status FROM user_books WHERE user_books.book_id = books.id AND user_books.user_id = ? AND user_books.deleted_at IS NULL) as user_status
            ', [$userId])
        )->groupBy('books.id', 'book_types.id');
    }

    /** The books on this user's list. */
    public static function userBooks(int $userId): Builder
    {
        return self::joinDetails(
            UserBook::selectRaw('
                user_books.id,
                books.name,
                book_types.name as book_type,
                books.cover_image_url,
                ' . self::SERIES_INFO . ',
                ' . self::AUTHOR . ',
                ' . self::userBookColumns() . ',
                user_books.book_id
            ')->join('books', 'books.id', 'user_books.book_id')
        )
        ->where('user_books.user_id', $userId)
        ->groupBy('user_books.id', 'books.id', 'book_types.id');
    }

    /** One book, with this user's entry when it is on their list. */
    public static function book(int $userId, $bookId): ?Book
    {
        $book = self::joinDetails(
            Book::selectRaw('
                books.id,
                books.name,
                book_types.name as book_type,
                books.cover_image_url,
                ' . self::SERIES_INFO . ',
                ' . self::AUTHOR . ',
                ' . self::userBookColumns() . '
            ')->leftJoin('user_books', function($join) use ($userId) {
                $join->on('user_books.book_id', 'books.id');
                $join->where('user_books.user_id', $userId);
                $join->whereNull('user_books.deleted_at');
            })
        )
        ->where('books.id', $bookId)
        ->groupBy('user_books.id', 'books.id', 'book_types.id')
        ->first();

        if (!$book) {
            return null;
        }

        $book->revision = self::revision($book->getAttributes());

        if ($book->notes_type === config('constants.notes_type.json_date_marked')) {
            $book->notes = $book->notes ? json_decode($book->notes, true) : [];
        }

        return self::present($book);
    }

    private static function joinDetails(Builder $query): Builder
    {
        return $query
            ->join('book_types', 'book_types.id', 'books.book_type_id')
            ->leftJoin('book_authors', 'book_authors.book_id', 'books.id')
            ->leftJoin('authors', 'authors.id', 'book_authors.author_id')
            ->leftJoin('book_series', 'book_series.book_id', 'books.id')
            ->leftJoin('series', 'series.id', 'book_series.series_id');
    }

    private static function userBookColumns(): string
    {
        $sqlDateFormat = env('SQL_DATE_FORMAT');

        return "
            user_books.status,
            user_books.started_reading,
            to_char(user_books.started_reading, '$sqlDateFormat') as started_reading_display,
            user_books.completed_reading,
            to_char(user_books.completed_reading, '$sqlDateFormat') as completed_reading_display,
            user_books.rating,
            CASE WHEN user_books.rating IS NOT NULL THEN CONCAT(user_books.rating, '/', 5) ELSE null END as rating_display,
            user_books.notes,
            user_books.notes_type,
            user_books.reading_medium
        ";
    }

    /** The order the user's list is shown in for a comma-separated status filter. */
    public static function userBooksOrder(?string $status): array
    {
        $columns = match ($status) {
            'READ' => ['completed_reading', 'updated_at'],
            'CURRENTLY_READING,READ' => ['completed_reading', 'started_reading', 'updated_at'],
            default => ['updated_at'],
        };

        return array_map(fn ($column) => ['column' => "user_books.$column", 'direction' => 'desc'], $columns);
    }

    /** Undo the repeats that joining several authors and series creates, and add the display names. */
    public static function present($book)
    {
        $series = is_string($book->series_info) ? json_decode($book->series_info, true) : $book->series_info;
        $book->series_info = collect($series)
            ->unique(fn ($place) => $place['name'] . '_' . $place['index'])
            ->sortBy('index')
            ->values()
            ->all();

        if (!empty($book->author)) {
            $book->author = implode(', ', array_unique(explode(', ', $book->author)));
        }

        $book->series_display_name = Formatter::formatSeriesInfo($book->series_info);
        $book->display_name = $book->name;

        if (!empty($book->series_display_name)) {
            $book->display_name .= ' (' . $book->series_display_name . ')';
        }

        // The pages read the display name from this field.
        $book->book = $book->display_name;

        return $book;
    }

    /**
     * Authors are ['author_id' => ..., 'role' => ...], or 'author_name' for one that may not exist yet.
     * Series are ['series_id' => ..., 'index' => ...].
     */
    public static function createBook(array $book, array $authors, array $series): int
    {
        return DB::transaction(function() use ($book, $authors, $series) {
            $bookId = Book::create($book)->id;

            foreach ($authors as $author) {
                $authorId = $author['author_id'] ?? null;

                if (!$authorId && !empty($author['author_name'])) {
                    $authorId = Author::firstOrCreate(
                        ['name' => $author['author_name']],
                        ['created_by' => Auth::id(), 'updated_by' => Auth::id()]
                    )->id;
                }

                if ($authorId) {
                    self::addAuthor($bookId, $authorId, $author['role'] ?? null);
                }
            }

            self::addSeries($bookId, $series);

            return $bookId;
        });
    }

    /** Replaces the book's series, and its authors unless none are given. */
    public static function updateBook($bookId, array $book, array $authors, array $series): void
    {
        DB::transaction(function() use ($bookId, $book, $authors, $series) {
            Book::where('id', $bookId)->update($book);

            if (count($authors) > 0) {
                BookAuthor::where('book_id', $bookId)->delete();

                foreach ($authors as $author) {
                    self::addAuthor($bookId, $author['author_id'], $author['role'] ?? null);
                }
            }

            BookSeries::where('book_id', $bookId)->delete();
            self::addSeries($bookId, $series);
        });
    }

    private static function addAuthor($bookId, $authorId, ?string $role): void
    {
        BookAuthor::create(['book_id' => $bookId, 'author_id' => $authorId, 'role' => $role]);
    }

    private static function addSeries($bookId, array $series): void
    {
        foreach ($series as $place) {
            BookSeries::create([
                'index' => $place['index'] ?? null,
                'book_id' => $bookId,
                'series_id' => $place['series_id']
            ]);
        }
    }

    /**
     * Makes calls that change a book, or create an author, a series or an entry, wait for each other until their
     * transaction ends. Apps send several at once, and each would otherwise work from what was there before the others.
     */
    public static function oneAtATime(): void
    {
        DB::select("SELECT pg_advisory_xact_lock(hashtext('bookworm.library'))");
    }

    /** The user's entry, or null when the book is not on their list. Nobody else can change or add it until the transaction ends. */
    public static function lockEntry(int $userId, $bookId): ?UserBook
    {
        $find = fn() => UserBook::where('user_id', $userId)->where('book_id', $bookId)->lockForUpdate()->first();

        if ($userBook = $find()) {
            return $userBook;
        }

        // There is no row to lock, and someone may be adding it right now.
        self::oneAtATime();

        return $find();
    }

    /**
     * Saves only the given fields of the user's entry, adding the book to their list if needed.
     * Refused with a 409 when the entry is no longer at the revision the changes were made from.
     */
    public static function saveUserBook(int $userId, $bookId, array $changes, ?string $baseRevision = null): void
    {
        // Dated notes arrive from the pages as an array.
        if (is_array($changes['notes'] ?? null)) {
            $changes['notes'] = json_encode($changes['notes']);
        }

        DB::transaction(function() use ($userId, $bookId, $changes, $baseRevision) {
            $userBook = self::lockEntry($userId, $bookId);

            if ($baseRevision !== null && $baseRevision !== self::revision($userBook?->getAttributes() ?? [])) {
                abort(409, 'This book was changed somewhere else.');
            }

            // Replaced notes are kept as a version.
            if ($userBook && array_key_exists('notes', $changes) && $userBook->notes !== null && $userBook->notes !== $changes['notes']) {
                UserBookNoteVersion::create([
                    'user_book_id' => $userBook->id,
                    'notes' => $userBook->notes,
                ]);
            }

            UserBook::updateOrCreate(['user_id' => $userId, 'book_id' => $bookId], $changes);
        });
    }
}
