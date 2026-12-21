<?php

namespace App\Http\Controllers;

use App\Models\UserBook;
use App\Classes\Paginator;
use App\Services\Library;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\HttpException;

class UserBooksController extends Controller
{
    public function index(Request $request)
    {
        $result = Paginator::generate(
            Library::userBooks(Auth::id())
            ->where(function($query) use ($request) {
                if (str_contains($request->status, ',')) {
                    $statuses = explode(',', $request->status);
                    $query->whereIn('user_books.status', $statuses);
                } else {
                    $query->where('user_books.status', $request->status);
                }
            })
            ->when($request->book_type, function($query) use ($request) {
                if (str_contains($request->book_type, ',')) {
                    $bookTypeIds = explode(',', $request->book_type);
                    $query->whereIn('books.book_type_id', $bookTypeIds);
                } else {
                    $query->where('books.book_type_id', $request->book_type);
                }
            }),
            [
                'sortBy' => Library::userBooksOrder($request->status),
                'filterColumns' => [
                    'books.name',
                    'authors.name'
                ],
                'requestSortBySubtitutions' => [
                    'started_reading_display' => 'started_reading',
                    'completed_reading_display' => 'completed_reading'
                ]
            ],
            $request
        );

        $result['paginator']->transform(function($item) {
            $item->revision = Library::revision($item->getAttributes());

            return Library::present($item);
        });

        return $result;
    }

    public function update(Request $request, $id)
    {
        $userBook = UserBook::where('id', $id)->where('user_id', Auth::id())->firstOrFail();

        try {
            Library::saveUserBook(Auth::id(), $userBook->book_id, [
                'reading_medium' => $request->reading_medium,
                'notes' => $request->notes,
                'rating' => $request->rating,
                'status' => $request->status,
                'started_reading' => $request->started_reading,
                'completed_reading' => $request->completed_reading
            ], $request->revision);
            // Moves the book to the top of its list, even when nothing else changed.
            $userBook->touch();
        } catch(HttpException $e) {
            throw $e;
        } catch(\Throwable $e) {
            return response($e->getMessage(), 500);
        }
    }

    public function destroy($id)
    {
        UserBook::where('id', $id)->where('user_id', Auth::id())->delete();
    }
}
