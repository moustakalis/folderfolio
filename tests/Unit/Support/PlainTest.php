<?php

declare(strict_types=1);

namespace FolderFolio\Tests\Unit\Support;

use FolderFolio\Modules\Import\SourceFolder;
use FolderFolio\Modules\Import\SourceTree;
use FolderFolio\Support\Plain;
use PHPUnit\Framework\TestCase;

/**
 * Security audit S13: a name is printed into a terminal by `wp folderfolio`,
 * and the control characters `sanitize_text_field()` leaves in are how a name
 * retitles the window or rewrites the screen.
 */
final class PlainTest extends TestCase
{
    public function test_control_characters_go_and_the_text_stays(): void
    {
        // ESC ] 0 ; … BEL sets a terminal's title; ESC [ 2 J clears it.
        $this->assertSame(']0;pwnedBrand', Plain::text("\x1b]0;pwned\x07Brand"));
        $this->assertSame('[2JLogos', Plain::text("\x1b[2JLogos"));
        $this->assertSame('ab', Plain::text("a\x00b"));
        $this->assertSame('ab', Plain::text("a\x7fb"));

        // The C1 controls: U+009B is CSI, an ESC [ in one character.
        $this->assertSame('[31mred', Plain::text("\u{9b}[31mred"));
        $this->assertSame('31mred', Plain::text("\u{9b}31mred"));
    }

    public function test_what_holds_a_name_together_is_kept(): void
    {
        // A zero-width joiner makes one emoji of three; a right-to-left mark
        // belongs in a right-to-left name. Neither is a control.
        $family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";
        $this->assertSame($family, Plain::text($family));
        $this->assertSame("\u{200F}שלום", Plain::text("\u{200F}שלום"));
        $this->assertSame('Ελληνικά — Brand 2026', Plain::text('Ελληνικά — Brand 2026'));
        $this->assertSame('', Plain::text(''));
    }

    /**
     * Security audit P1: with a right-to-left override in front of it,
     * `gnp.exe` is drawn as `exe.png` — in the rail, and as the name of the
     * ZIP a folder downloads as.
     */
    public function test_a_name_cannot_turn_the_text_after_it_around(): void
    {
        $this->assertSame('rtl gnp.exe', Plain::text("rtl \u{202E}gnp.exe"));

        // All nine: the embeddings and overrides, their pop, the isolates
        // and theirs.
        foreach (["\u{202A}", "\u{202B}", "\u{202C}", "\u{202D}", "\u{202E}", "\u{2066}", "\u{2067}", "\u{2068}", "\u{2069}"] as $turn) {
            $this->assertSame('ab', Plain::text("a{$turn}b"), sprintf('U+%04X', mb_ord($turn)));
        }

        // A name in a right-to-left script needs none of them, and keeps
        // its marks: the left-to-right and right-to-left marks stay.
        $this->assertSame('שלום Brand', Plain::text('שלום Brand'));
        $this->assertSame("مرحبا\u{200E} 2026", Plain::text("مرحبا\u{200E} 2026"));
        $this->assertSame("\u{200F}שלום", Plain::text("\u{200F}\u{202E}שלום"));
    }

    public function test_bytes_that_are_not_utf8_still_lose_their_controls(): void
    {
        $this->assertSame("\xff[0mx", Plain::text("\xff\x1b[0mx"));
    }

    public function test_a_folder_that_cannot_be_placed_is_named_without_them(): void
    {
        // Two folders that are each other's parent: neither is ever reached,
        // and both are named in the report an administrator reads in a
        // terminal.
        $tree = SourceTree::of([
            new SourceFolder(1, 2, "\x1b]0;one\x07A"),
            new SourceFolder(2, 1, "B\x1b[2J"),
            new SourceFolder(3, null, "Top\x1b[1m"),
        ]);

        $this->assertSame([']0;oneA', 'B[2J'], array_column($tree->unreachable, 'name'));
        $this->assertSame([['Top[1m']], array_column($tree->entries, 'trail'));
    }
}
