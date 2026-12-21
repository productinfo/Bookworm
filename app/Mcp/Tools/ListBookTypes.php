<?php

namespace App\Mcp\Tools;

use App\Mcp\BookwormTool;
use App\Models\BookType;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_book_types')]
#[Description('List the types a book can have, such as Novel or Manga.')]
#[IsReadOnly]
class ListBookTypes extends BookwormTool
{
    public function handle(Request $request): ResponseFactory
    {
        $this->arguments($request, []);

        return Response::structured(['book_types' => BookType::orderBy('sort_order')->pluck('name')->all()]);
    }
}
