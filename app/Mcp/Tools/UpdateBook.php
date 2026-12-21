<?php

namespace App\Mcp\Tools;

use App\Mcp\BookwormTool;
use App\Models\BookAuthor;
use App\Models\BookSeries;
use App\Services\Library;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('update_book')]
#[Description('Correct a book itself: title, type, authors, series or cover. Only the given fields change. authors and series each replace the whole list. Everyone on this Bookworm sees the change. For status, rating or dates use update_my_book.')]
#[IsDestructive]
class UpdateBook extends BookwormTool
{
    public function handle(Request $request): ResponseFactory
    {
        $args = $this->arguments($request, [
            'book_id' => ['required', 'integer'],
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'book_type' => ['sometimes', 'required', 'string'],
            'authors' => ['sometimes', 'required', 'array'],
        ] + $this->bookRules());

        return Response::structured(DB::transaction(function () use ($args) {
            // Before reading, since what is not given is written back as it was read.
            Library::oneAtATime();
            $book = $this->requireBook($args['book_id']);

            if (count($args) === 1) {
                $this->fail('book_id', 'Nothing to change. Give at least one other field.');
            }

            $authors = isset($args['authors'])
                ? $this->resolveAuthors($args['authors'])
                : BookAuthor::where('book_id', $book->id)->orderBy('id')->get(['author_id', 'role'])->toArray();

            $series = isset($args['series'])
                ? $this->resolveSeries($args['series'], array_column($authors, 'author_id'), BookSeries::where('book_id', $book->id)->pluck('series_id')->all())
                : BookSeries::where('book_id', $book->id)->orderBy('id')->get(['series_id', 'index'])->toArray();

            Library::updateBook($book->id, [
                'name' => trim($args['title'] ?? $book->name),
                'book_type_id' => isset($args['book_type']) ? $this->bookTypeId($args['book_type']) : $book->book_type_id,
                'cover_image_url' => array_key_exists('cover_image_url', $args) ? $args['cover_image_url'] : $book->cover_image_url,
            ], $authors, $series);

            return $this->details($book->id);
        }));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'book_id' => $schema->integer()->required(),
            'title' => $schema->string()->description('Without the series, which has its own argument.'),
            'book_type' => $schema->string()->description('A name from list_book_types.'),
        ] + $this->bookSchema($schema);
    }
}
