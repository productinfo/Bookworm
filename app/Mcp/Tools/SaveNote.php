<?php

namespace App\Mcp\Tools;

use App\Mcp\BookwormTool;
use App\Services\Library;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('save_note')]
#[Description('Save a note for a date on a book on the user\'s list, in their exact words. A date that already has a note gets the new text added below it, unless mode is replace.')]
#[IsDestructive]
class SaveNote extends BookwormTool
{
    public function handle(Request $request): ResponseFactory
    {
        $args = $this->arguments($request, [
            'book_id' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            'text' => ['required', 'string'],
            'mode' => ['sometimes', Rule::in(['append', 'replace'])],
            'revision' => ['sometimes', 'string'],
        ]);

        return Response::structured(DB::transaction(function () use ($args) {
            $entry = $this->requireEntry($args['book_id']);
            $notes = $this->dateMarkedNotes($entry, orEmpty: true);
            $sameDate = $this->notesOn($notes, $args['date']);

            if (($args['mode'] ?? 'append') === 'replace') {
                $position = $this->onlyNoteOn($notes, $args['date']);
                $this->requireLatest($entry, $args['revision'] ?? null);
                $notes[$position]['text'] = $args['text'];
            } elseif ($sameDate) {
                // Null for a note the page has added and nobody has written in yet.
                $text = &$notes[end($sameDate)]['text'];
                $text = trim($text ?? '') === '' ? $args['text'] : "$text\n\n{$args['text']}";
            } else {
                // Notes run oldest first, so one for an earlier day goes in its place.
                $later = array_filter($notes, fn ($note) => $note['date'] > $args['date']);
                $position = $later ? array_key_first($later) : count($notes);
                array_splice($notes, $position, 0, [['date' => $args['date'], 'text' => $args['text']]]);
            }

            Library::saveUserBook($this->userId(), $args['book_id'], [
                'notes_type' => self::NOTES_TYPES['date_marked'],
                'notes' => json_encode($notes),
            ]);

            return $this->details($args['book_id']);
        }));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'book_id' => $schema->integer()->required(),
            'date' => $schema->string()->description('YYYY-MM-DD, in the user\'s calendar.')->required(),
            'text' => $schema->string()->description('The note exactly as the user gave it. Line breaks are kept.')->required(),
            'mode' => $schema->string()->enum(['append', 'replace'])->description('Default append. replace overwrites that date\'s note.'),
            'revision' => $schema->string()->description('The revision of my_entry from get_book or the last change. Needed for replace.'),
        ];
    }
}
