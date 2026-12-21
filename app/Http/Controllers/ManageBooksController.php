<?php

namespace App\Http\Controllers;

use App\Models\Book;
use App\Classes\Paginator;
use App\Models\BookAuthor;
use App\Models\BookSeries;
use App\Services\Library;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ManageBooksController extends Controller
{
    public function index(Request $request)
    {
        $bookColumn = "CASE WHEN series.name IS NOT NULL THEN CONCAT(books.name, ' (', series.name, ' #', book_series.index, ')') ELSE books.name END";

        $result = Paginator::generate(
            Library::books(Auth::id()),
            [
                'sortBy' => 'books.updated_at',
                'sortOrder' => 'DESC',
                'filterColumns' => [
                    DB::raw($bookColumn),
                    'authors.name'
                ]
            ],
            $request
        );

        $result['paginator']->transform(fn ($item) => Library::present($item));

        return $result;
    }

    private function stringContains($haystack, $needle)
    {
        return strpos($haystack, $needle) !== false;
    }

    public function store(Request $request)
    {
        try {
            $bookId = Library::createBook(
                $request->only('name', 'book_type_id', 'cover_image_url'),
                $request->authors,
                $request->series ?? []
            );

            return response()->json(['id' => $bookId]);
        } catch(\Throwable $e) {
            if($this->stringContains($e->getMessage(), 'duplicate key value violates unique constraint "book_id_author_id_unique"')) {
                return response('Duplicate author in book', 400);
            }

            if($this->stringContains($e->getMessage(), 'duplicate key value violates unique constraint "book_id_series_id_unique"')) {
                return response('Duplicate series entry: same book cannot be added to the same series with the same index', 400);
            }

            return response($e->getMessage(), 500);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            Library::updateBook(
                $id,
                [
                    'name' => $request->name,
                    'book_type_id' => $request->book_type_id,
                    'cover_image_url' => $request->cover_image_url
                ],
                $request->authors,
                $request->series ?? []
            );
        } catch(\Throwable $e) {
            if($this->stringContains($e->getMessage(), 'duplicate key value violates unique constraint "book_id_author_id_unique"')) {
                return response('Duplicate author in book', 400);
            }

            if($this->stringContains($e->getMessage(), 'duplicate key value violates unique constraint "book_id_series_id_unique"')) {
                return response('Duplicate series entry: same book cannot be added to the same series with the same index', 400);
            }

            return response($e->getMessage(), 500);
        }
    }

    public function destroy($id)
    {
        DB::beginTransaction();

        try {
            BookSeries::where('book_id', $id)->delete();
            BookAuthor::where('book_id', $id)->delete();
            Book::where('id', $id)->delete();

            DB::commit();
        } catch(\Throwable $e) {
            DB::rollBack();

            return response("This book is still on someone's list or in a Recycle Bin, so it can't be deleted", 500);
        }
    }

    public function getAuthors($id)
    {
        return BookAuthor::where('book_id', $id)
        ->join('authors', 'authors.id', 'book_authors.author_id')
        ->select('book_authors.id', 'book_authors.author_id', 'authors.name', 'book_authors.role')
        ->get();
    }

    public function getSeries($id)
    {
        return BookSeries::where('book_id', $id)
        ->join('series', 'series.id', 'book_series.series_id')
        ->select('book_series.id', 'book_series.series_id', 'series.name', 'book_series.index')
        ->orderBy('book_series.index')
        ->get();
    }

    public function updateBookType(Request $request, $id)
    {
        try {
            $request->validate([
                'book_type_id' => 'required|exists:book_types,id'
            ]);

            Book::where('id', $id)->update([
                'book_type_id' => $request->book_type_id
            ]);

            return response()->json(['message' => 'Book type updated successfully']);
        } catch(\Throwable $e) {
            return response($e->getMessage(), 500);
        }
    }

    public function getAuthorsAndSeries($id)
    {
        return [
            'authors' => $this->getAuthors($id),
            'series' => $this->getSeries($id)
        ];
    }
}
