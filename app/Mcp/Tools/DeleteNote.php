<?php

namespace App\Mcp\Tools;

use App\Mcp\BookwormTool;
use App\Services\Library;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('delete_note')]
#[Description('Delete the note the user has for one date on a book. Only when they ask for it.')]
#[IsDestructive]
class DeleteNote extends BookwormTool
{
    public function handle(Request $request): ResponseFactory
    {
        $args = $this->arguments($request, [
            'book_id' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            'revision' => ['sometimes', 'string'],
        ]);

        return Response::structured(DB::transaction(function () use ($args) {
            $entry = $this->requireEntry($args['book_id']);
            $notes = $this->dateMarkedNotes($entry);
            $position = $this->onlyNoteOn($notes, $args['date']);
            $this->requireLatest($entry, $args['revision'] ?? null);
            array_splice($notes, $position, 1);

            Library::saveUserBook($this->userId(), $args['book_id'], ['notes' => json_encode($notes)]);

            return $this->details($args['book_id']);
        }));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'book_id' => $schema->integer()->required(),
            'date' => $schema->string()->description('YYYY-MM-DD, as get_book shows it.')->required(),
            'revision' => $schema->string()->description('The revision of my_entry from get_book or the last change.')->required(),
        ];
    }
}
