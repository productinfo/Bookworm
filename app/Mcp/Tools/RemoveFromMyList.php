<?php

namespace App\Mcp\Tools;

use App\Mcp\BookwormTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('remove_from_my_list')]
#[Description('Take a book off the user\'s list. Their status, dates, rating and notes for it go to the Recycle Bin, where only the user can restore them, in Bookworm. Adding the book again starts a fresh entry without them. The book itself stays in Bookworm. For a book they stopped reading, set the status to ABANDONED with update_my_book instead.')]
#[IsDestructive]
class RemoveFromMyList extends BookwormTool
{
    public function handle(Request $request): ResponseFactory
    {
        $args = $this->arguments($request, ['book_id' => ['required', 'integer']]);

        return Response::structured(DB::transaction(function () use ($args) {
            $entry = $this->requireEntry($args['book_id']);
            $removed = $this->details($args['book_id']);
            $entry->delete();

            return ['removed' => $removed, 'restore' => 'The user can restore it from the Recycle Bin on the Home page.'];
        }));
    }

    public function schema(JsonSchema $schema): array
    {
        return ['book_id' => $schema->integer()->required()];
    }
}
