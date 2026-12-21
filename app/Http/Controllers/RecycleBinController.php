<?php

namespace App\Http\Controllers;

use App\Models\UserBook;
use App\Services\Library;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** The entries a user has taken off their list. AI apps can put one here, and only the user can restore or delete it. */
class RecycleBinController extends Controller
{
    public function index()
    {
        return Library::userBooks(Auth::id())
            ->onlyTrashed()
            ->addSelect('user_books.deleted_at')
            ->orderByDesc('user_books.deleted_at')
            ->orderByDesc('user_books.id')
            ->get()
            ->map(fn ($entry) => Library::present($entry))
            ->map(fn ($entry) => [
                'id' => $entry->id,
                'book' => $entry->display_name,
                'author' => $entry->author,
                'status' => $entry->status,
                'has_notes' => !in_array($entry->notes, [null, '', '[]'], true),
                'deleted_at' => $entry->deleted_at,
            ]);
    }

    public function restore($id)
    {
        try {
            $restored = DB::transaction(fn () => $this->entries()->where('id', $id)->restore());
        } catch (UniqueConstraintViolationException) {
            return response('This book is on your list again. Remove it there first to restore this one.', 409);
        }

        abort_if($restored === 0, 404);
    }

    public function destroy($id)
    {
        abort_if($this->entries()->where('id', $id)->forceDelete() === 0, 404);
    }

    /** Deletes the entries the page showed, not one that came in since. */
    public function empty(Request $request)
    {
        $request->validate(['ids' => ['required', 'array'], 'ids.*' => ['integer']]);

        $this->entries()->whereIn('id', $request->ids)->forceDelete();
    }

    /** Changed in one statement each, so an entry restored a moment ago is never deleted. */
    private function entries()
    {
        return UserBook::onlyTrashed()->where('user_id', Auth::id());
    }
}
