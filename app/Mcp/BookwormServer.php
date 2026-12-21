<?php

namespace App\Mcp;

use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('bookworm')]
#[Version('1.0.0')]
#[Instructions(<<<'TEXT'
    Bookworm tracks the books its user reads, listens to or plans to. Books, authors and series are shared by everyone on this Bookworm. Each user has their own list: status, dates, rating, medium and notes.
    Call search_books before add_book, so a book that already exists is put on the list with update_my_book instead of being added twice.
    Pass dates as YYYY-MM-DD in the user's own calendar. Save notes in the user's exact words.
    Look at how the user's recent entries are filled in with list_my_books, and fill in new ones the same way. An audiobook, for example, may have its own book type and a reading medium such as Audible.
    TEXT)]
class BookwormServer extends Server
{
    protected array $tools = [
        Tools\SearchBooks::class,
        Tools\ListMyBooks::class,
        Tools\GetBook::class,
        Tools\ListBookTypes::class,
        Tools\AddBook::class,
        Tools\UpdateBook::class,
        Tools\UpdateMyBook::class,
        Tools\SaveNote::class,
        Tools\DeleteNote::class,
        Tools\RemoveFromMyList::class,
    ];
}
