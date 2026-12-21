<?php

namespace App\Mcp\Tools;

use App\Mcp\BookwormTool;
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

#[Name('update_my_book')]
#[Description('Change the user\'s own entry for a book, or put an existing book on their list. Only the given fields change, and null clears one. Dates are not filled in from the status, so pass started_reading when they start and completed_reading when they finish.')]
#[IsDestructive]
class UpdateMyBook extends BookwormTool
{
    public function handle(Request $request): ResponseFactory
    {
        $args = $this->arguments($request, [
            'book_id' => ['required', 'integer'],
            'status' => ['sometimes', Rule::in(self::STATUSES)],
            'plain_notes' => ['sometimes', 'nullable', 'string'],
            'revision' => ['sometimes', 'string'],
        ] + $this->entryRules());

        return Response::structured(DB::transaction(function () use ($args) {
            $book = $this->requireBook($args['book_id']);
            $entry = Library::lockEntry($this->userId(), $book->id);

            if (!array_diff(array_keys($args), ['book_id', 'revision'])) {
                $this->fail('book_id', 'Nothing to change. Give at least one other field.');
            }

            if (!$entry && !isset($args['status'])) {
                $this->fail('status', "\"{$book->name}\" is not on the user's list yet. Give a status to add it.");
            }

            $changes = Arr::only($args, self::ENTRY_FIELDS);
            $notesType = $entry->notes_type ?? self::NOTES_TYPES['plain'];

            if (isset($args['notes_type']) && self::NOTES_TYPES[$args['notes_type']] !== $notesType) {
                if ($entry && !in_array($entry->notes, [null, '', '[]'], true)) {
                    $this->fail('notes_type', 'This entry has notes, and changing their type would lose them.');
                }

                $notesType = self::NOTES_TYPES[$args['notes_type']];
                $changes['notes_type'] = $notesType;
                $changes['notes'] = null;
            }

            if (array_key_exists('plain_notes', $args)) {
                if ($notesType !== self::NOTES_TYPES['plain']) {
                    $this->fail('plain_notes', 'This entry has a note per date. Use save_note.');
                }

                if ($entry && !in_array($entry->notes, [null, '', '[]'], true)) {
                    $this->requireLatest($entry, $args['revision'] ?? null);
                }

                $changes['notes'] = $args['plain_notes'];
            }

            // Empty when the only field given is the notes type the entry already has.
            if ($changes) {
                Library::saveUserBook($this->userId(), $book->id, $changes);
            }

            return $this->details($book->id);
        }));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'book_id' => $schema->integer()->required(),
            'status' => $schema->string()->enum(self::STATUSES)->description('Required when the book is not on the user\'s list yet.'),
        ] + $this->entrySchema($schema) + [
            'plain_notes' => $schema->string()->nullable()->description('Replaces the whole text of an entry whose notes_type is plain. Read it with get_book first and keep what should stay.'),
            'revision' => $schema->string()->description('The revision of my_entry from get_book or the last change. Needed when plain_notes replaces a text that is already there.'),
        ];
    }
}
