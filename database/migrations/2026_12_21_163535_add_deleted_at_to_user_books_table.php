<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::table('user_books', function (Blueprint $table) {
            $table->softDeletes();
            $table->dropUnique('user_id_book_id_unique');
        });

        // A book is on a list once, and can be in the Recycle Bin any number of times.
        DB::statement('CREATE UNIQUE INDEX user_id_book_id_unique ON user_books (user_id, book_id) WHERE deleted_at IS NULL');
    }

    /** Puts what is in the Recycle Bin back on the lists. Fails, changing nothing, while a user has the same book more than once across the two. */
    public function down()
    {
        DB::statement('DROP INDEX user_id_book_id_unique');

        Schema::table('user_books', function (Blueprint $table) {
            $table->dropSoftDeletes();
            $table->unique(['user_id', 'book_id'], 'user_id_book_id_unique');
        });
    }
};
