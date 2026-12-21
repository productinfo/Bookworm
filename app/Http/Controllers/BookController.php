<?php

namespace App\Http\Controllers;

use App\Services\Library;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class BookController extends Controller
{
    public function getBook($id)
    {
        return Library::book(Auth::id(), $id) ?? abort(404);
    }

    public function postBook(Request $request, $id)
    {
        try {
            // Read back before anyone else can save, so the page never takes their change for its own.
            return DB::transaction(function() use ($request, $id) {
                Library::saveUserBook(Auth::id(), $id, [
                    'reading_medium' => $request->reading_medium,
                    'notes_type' => $request->notes_type,
                    'notes' => $request->notes,
                    'rating' => $request->rating,
                    'status' => $request->status,
                    'started_reading' => $request->started_reading,
                    'completed_reading' => $request->completed_reading
                ], $request->revision);

                return Library::book(Auth::id(), $id);
            });
        } catch(HttpException $e) {
            throw $e;
        } catch(\Throwable $e) {
            return response($e->getMessage(), 500);
        }
    }

    public function addToList(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|in:TO_READ,CURRENTLY_READING,READ,ABANDONED',
        ]);

        Library::saveUserBook(Auth::id(), $id, ['status' => $request->status]);
    }
}
