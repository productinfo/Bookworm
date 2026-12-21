<?php

namespace App\Mcp\Tools;

use App\Mcp\BookwormTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_book')]
#[Description('Read one book with the user\'s own entry and all their notes. my_entry is null when the book is not on their list.')]
#[IsReadOnly]
class GetBook extends BookwormTool
{
    public function handle(Request $request): ResponseFactory
    {
        $args = $this->arguments($request, ['book_id' => ['required', 'integer']]);
        $this->requireBook($args['book_id']);

        return Response::structured($this->details($args['book_id']));
    }

    public function schema(JsonSchema $schema): array
    {
        return ['book_id' => $schema->integer()->description('From search_books or list_my_books.')->required()];
    }
}
