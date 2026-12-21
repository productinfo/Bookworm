<?php

namespace App\Mcp\Tools;

use App\Mcp\BookwormTool;
use App\Models\Book;
use App\Models\BookAuthor;
use App\Services\Library;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('add_book')]
#[Description('Add a book that is not in Bookworm yet, and put it on the user\'s list. Check with search_books first. For a book that is already there, use update_my_book.')]
#[IsDestructive(false)]
class AddBook extends BookwormTool
{
    public function handle(Request $request): ResponseFactory
    {
        $args = $this->arguments($request, [
            'title' => ['required', 'string', 'max:255'],
            'book_type' => ['required', 'string'],
            'authors' => ['required', 'array'],
            'status' => ['required', Rule::in(self::STATUSES)],
            'allow_duplicate' => ['sometimes', 'boolean'],
        ] + $this->bookRules() + $this->entryRules());

        return Response::structured(DB::transaction(function () use ($args) {
            $title = trim($args['title']);
            $typeId = $this->bookTypeId($args['book_type']);
            $authors = $this->resolveAuthors($args['authors']);
            $authorIds = array_column($authors, 'author_id');

            $existing = Book::whereRaw('LOWER(TRIM(name)) = LOWER(?)', [$title])
                ->whereIn('id', BookAuthor::whereIn('author_id', $authorIds)->select('book_id'))
                ->first();

            if ($existing && !($args['allow_duplicate'] ?? false)) {
                $this->fail('title', "This book is already in Bookworm as book {$existing->id}. Put it on the list with update_my_book. Only for a separate edition, such as its audiobook, call add_book again with allow_duplicate.");
            }

            $bookId = Library::createBook(
                ['name' => $title, 'book_type_id' => $typeId, 'cover_image_url' => $args['cover_image_url'] ?? null],
                $authors,
                $this->resolveSeries($args['series'] ?? [], $authorIds)
            );

            $entry = Arr::only($args, self::ENTRY_FIELDS);
            if (isset($args['notes_type'])) {
                $entry['notes_type'] = self::NOTES_TYPES[$args['notes_type']];
            }
            Library::saveUserBook($this->userId(), $bookId, $entry);

            return $this->details($bookId);
        }));
    }

    public function schema(JsonSchema $schema): array
    {
        $book = $this->bookSchema($schema);
        $book['authors']->required();

        return [
            'title' => $schema->string()->description('Without the series, which has its own argument.')->required(),
            'book_type' => $schema->string()->description('A name from list_book_types.')->required(),
        ] + $book + [
            'status' => $schema->string()->enum(self::STATUSES)->description('Where it goes on the user\'s list.')->required(),
        ] + $this->entrySchema($schema) + [
            'allow_duplicate' => $schema->boolean()->description('Add it even though a book with this title and author exists.'),
        ];
    }
}
