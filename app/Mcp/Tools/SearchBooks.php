<?php

namespace App\Mcp\Tools;

use App\Mcp\BookwormTool;
use App\Services\Library;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('search_books')]
#[Description('Find books in Bookworm, on the user\'s list or not. Every word must be in the title, an author or a series. my_status is null when the book is not on the user\'s list.')]
#[IsReadOnly]
class SearchBooks extends BookwormTool
{
    public function handle(Request $request): ResponseFactory
    {
        $args = $this->arguments($request, [
            'query' => ['required', 'string'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        return Response::structured($this->page(
            $this->matching(Library::books($this->userId()), $args['query'])->orderBy('books.name')->orderBy('books.id'),
            $args['page'] ?? 1,
            fn ($book) => [
                'book_id' => $book->id,
                'display_name' => $book->display_name,
                'author' => $book->author,
                'book_type' => $book->book_type,
                'my_status' => $book->user_status,
            ]
        ));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('Words from the title, author or series.')->required(),
            'page' => $schema->integer()->min(1)->description('Default 1.'),
        ];
    }
}
