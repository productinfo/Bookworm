<?php

namespace App\Mcp\Tools;

use App\Mcp\BookwormTool;
use App\Services\Library;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_my_books')]
#[Description('List the books on the user\'s list, in the order the app shows them. By default the ones without a finish date come first, then the most recently finished. Notes are left out: read them with get_book.')]
#[IsReadOnly]
class ListMyBooks extends BookwormTool
{
    public function handle(Request $request): ResponseFactory
    {
        $args = $this->arguments($request, [
            'status' => ['sometimes', 'array', 'min:1'],
            'status.*' => ['distinct', Rule::in(self::STATUSES)],
            'book_type' => ['sometimes', 'string'],
            'query' => ['sometimes', 'nullable', 'string'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $statuses = $args['status'] ?? ['CURRENTLY_READING', 'READ'];
        sort($statuses);

        $books = $this->matching(Library::userBooks($this->userId()), $args['query'] ?? null)
            ->whereIn('user_books.status', $statuses);

        if (isset($args['book_type'])) {
            $books->where('books.book_type_id', $this->bookTypeId($args['book_type']));
        }

        foreach (Library::userBooksOrder(implode(',', $statuses)) as $order) {
            $books->orderBy($order['column'], $order['direction']);
        }
        // Imported books share their times, and without a last word a page could repeat or skip some.
        $books->orderByDesc('user_books.id');

        return Response::structured($this->page($books, $args['page'] ?? 1, fn ($book) => [
            'book_id' => $book->book_id,
            'display_name' => $book->display_name,
            'author' => $book->author,
            'book_type' => $book->book_type,
        ] + $this->entry($book) + ['has_notes' => !in_array($book->notes, [null, '', '[]'], true)]));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->array()->items($schema->string()->enum(self::STATUSES))->description('Default CURRENTLY_READING and READ.'),
            'book_type' => $schema->string()->description('Only this type, by its name from list_book_types.'),
            'query' => $schema->string()->description('Words that must be in the title, author or series.'),
            'page' => $schema->integer()->min(1)->description('Default 1.'),
        ];
    }
}
