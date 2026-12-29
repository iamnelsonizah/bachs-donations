<?php
/**
 * A small PDF writer: text, lines, and boxes on A4 pages.
 *
 * It embeds the letters it uses from the bundled DejaVu font, because the fonts
 * built into PDF readers have no naira sign and lack many Nigerian letters.
 * Positions are in points from the top left corner.
 *
 * @package BachsDonations
 */

namespace BachsDonations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Pdf {
	const WIDTH  = 595;
	const HEIGHT = 842;

	/** @var string[] Drawing commands, one string per page. */
	private $pages = array( '' );

	/** @var array[] Parsed fonts, keyed by "regular" and "bold". */
	private $fonts = array();

	/** @var array[] Glyph numbers already looked up, by font and letter. */
	private $found = array();

	/** @var string */
	private $title;

	public function __construct( $title ) {
		$this->title = $title;
		$this->fonts = array(
			'regular' => self::read_font( BACHS_DONATIONS_DIR . 'assets/fonts/DejaVuSans.ttf' ),
			'bold'    => self::read_font( BACHS_DONATIONS_DIR . 'assets/fonts/DejaVuSans-Bold.ttf' ),
		);
	}

	public function add_page() {
		$this->pages[] = '';
	}

	/** Write a label and "page 1 of 3" at the bottom when there is more than one page. */
	public function number_pages( $label ) {
		$pages = $this->pages;
		$count = count( $pages );
		for ( $i = 0; $count > 1 && $i < $count; $i++ ) {
			$this->pages = array( '' );
			$this->text( $label, 50, 818, 8, '#55635c' );
			$this->text( sprintf( __( 'Page %1$d of %2$d', 'bachs-donations' ), $i + 1, $count ), 545, 818, 8, '#55635c', 'regular', 'right' );
			$pages[ $i ] .= $this->pages[0];
		}
		$this->pages = $pages;
	}

	/**
	 * Write one line of text.
	 *
	 * @param string $text UTF-8 text.
	 * @param float  $x Left edge, or right edge when $align is "right".
	 * @param float  $y Baseline.
	 */
	public function text( $text, $x, $y, $size = 10, $color = '#1b2622', $font = 'regular', $align = 'left' ) {
		if ( 'right' === $align ) {
			$x -= $this->width( $text, $size, $font );
		}
		$hex = '';
		foreach ( self::codes( $text ) as $code ) {
			$code  = $this->lookup( $font, $code ) ? $code : 63;
			$glyph = $this->glyph( $font, $code );
			$hex  .= sprintf( '%04X', $glyph );
			$this->fonts[ $font ]['used'][ $glyph ] = $code;
		}
		$this->draw( sprintf( 'BT %s rg /%s %s Tf %s %s Td <%s> Tj ET', self::rgb( $color ), 'bold' === $font ? 'F2' : 'F1', self::number( $size ), self::number( $x ), self::number( self::HEIGHT - $y ), $hex ) );
	}

	/**
	 * Write text over as many lines as it needs.
	 *
	 * @return float Baseline for the next line.
	 */
	public function paragraph( $text, $x, $y, $width, $size = 10, $color = '#1b2622', $font = 'regular' ) {
		foreach ( $this->wrap( $text, $width, $size, $font ) as $line ) {
			$this->text( $line, $x, $y, $size, $color, $font );
			$y += $size * 1.5;
		}
		return $y;
	}

	/** Break text into lines that fit. Words that are too long are cut. */
	public function wrap( $text, $width, $size, $font = 'regular' ) {
		$lines = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $part ) {
			$line = '';
			foreach ( preg_split( '/[ \t]+/', trim( $part ) ) as $word ) {
				$longer = '' === $line ? $word : $line . ' ' . $word;
				if ( $this->width( $longer, $size, $font ) <= $width ) {
					$line = $longer;
					continue;
				}
				if ( '' !== $line ) {
					$lines[] = $line;
				}
				$line = '';
				foreach ( self::letters( $word ) as $letter ) {
					if ( '' !== $line && $this->width( $line . $letter, $size, $font ) > $width ) {
						$lines[] = $line;
						$line    = '';
					}
					$line .= $letter;
				}
			}
			$lines[] = $line;
		}
		return $lines;
	}

	public function width( $text, $size, $font = 'regular' ) {
		$total = 0;
		foreach ( self::codes( $text ) as $code ) {
			$total += $this->advance( $font, $this->glyph( $font, $code ) );
		}
		return $total * $size / 1000;
	}

	public function box( $x, $y, $width, $height, $color ) {
		$this->draw( sprintf( '%s rg %s %s %s %s re f', self::rgb( $color ), self::number( $x ), self::number( self::HEIGHT - $y - $height ), self::number( $width ), self::number( $height ) ) );
	}

	public function line( $x, $y, $width, $color = '#d9e0dc' ) {
		$this->box( $x, $y, $width, 0.8, $color );
	}

	/** Return the finished file. */
	public function output() {
		$count   = count( $this->pages );
		$objects = array();
		$kids    = array();
		// 1 catalog, 2 page list, 3 details, 4-8 regular font, 9-13 bold font, then pages.
		for ( $i = 0; $i < $count; $i++ ) {
			$kids[] = ( 14 + 2 * $i ) . ' 0 R';
		}
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
		$objects[2] = '<< /Type /Pages /Count ' . $count . ' /Kids [' . implode( ' ', $kids ) . '] >>';
		$objects[3] = '<< /Title <' . strtoupper( bin2hex( "\xFE\xFF" . self::utf16( $this->title ) ) ) . '> /Producer (Bachs Donations) >>';
		$objects   += $this->font_objects( 'regular', 4 ) + $this->font_objects( 'bold', 9 );
		foreach ( $this->pages as $i => $commands ) {
			$objects[ 14 + 2 * $i ] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::WIDTH . ' ' . self::HEIGHT . '] /Resources << /Font << /F1 4 0 R /F2 9 0 R >> >> /Contents ' . ( 15 + 2 * $i ) . ' 0 R >>';
			$objects[ 15 + 2 * $i ] = self::stream( $commands );
		}
		ksort( $objects );
		$file    = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = '';
		foreach ( $objects as $number => $object ) {
			$offsets .= sprintf( "%010d 00000 n \n", strlen( $file ) );
			$file    .= $number . " 0 obj\n" . $object . "\nendobj\n";
		}
		$size = count( $objects ) + 1;
		return $file . "xref\n0 $size\n0000000000 65535 f \n" . $offsets . "trailer\n<< /Size $size /Root 1 0 R /Info 3 0 R >>\nstartxref\n" . strlen( $file ) . "\n%%EOF\n";
	}

	private function draw( $command ) {
		$this->pages[ count( $this->pages ) - 1 ] .= $command . "\n";
	}

	/* ---------- Fonts ---------- */

	private static function read_font( $path ) {
		static $cache = array();
		if ( isset( $cache[ $path ] ) ) {
			return $cache[ $path ];
		}
		$data = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- a file of this plugin.
		if ( false === $data ) {
			throw new \RuntimeException( 'A receipt font is missing.' );
		}
		$tables = array();
		for ( $i = 0, $count = self::u16( $data, 4 ); $i < $count; $i++ ) {
			$at                                  = 12 + 16 * $i;
			$tables[ substr( $data, $at, 4 ) ] = array( self::u32( $data, $at + 8 ), self::u32( $data, $at + 12 ) );
		}
		// Unicode subtable, format 4: ranges of letters.
		$cmap = 0;
		for ( $i = 0, $count = self::u16( $data, $tables['cmap'][0] + 2 ); $i < $count; $i++ ) {
			$at = $tables['cmap'][0] + self::u32( $data, $tables['cmap'][0] + 8 + 8 * $i );
			if ( 4 === self::u16( $data, $at ) ) {
				$cmap = $at;
			}
		}
		$cache[ $path ] = array(
			'data'    => $data,
			'tables'  => $tables,
			'cmap'    => $cmap,
			'units'   => self::u16( $data, $tables['head'][0] + 18 ),
			'long'    => 1 === self::u16( $data, $tables['head'][0] + 50 ),
			'metrics' => self::u16( $data, $tables['hhea'][0] + 34 ),
			'glyphs'  => self::u16( $data, $tables['maxp'][0] + 4 ),
			'used'    => array(),
		);
		return $cache[ $path ];
	}

	/** Find the drawing for a letter, or the question mark when the font has none. */
	private function glyph( $font, $code ) {
		if ( ! isset( $this->found[ $font ][ $code ] ) ) {
			$this->found[ $font ][ $code ] = $this->find_glyph( $font, $code );
		}
		return $this->found[ $font ][ $code ];
	}

	private function find_glyph( $font, $code ) {
		$glyph = $this->lookup( $font, $code );
		return $glyph || 63 === $code ? $glyph : $this->lookup( $font, 63 );
	}

	private function lookup( $font, $code ) {
		$data = $this->fonts[ $font ]['data'];
		$at   = $this->fonts[ $font ]['cmap'];
		if ( $code > 0xFFFF ) {
			return 0;
		}
		$double = self::u16( $data, $at + 6 );
		for ( $i = 0; $i < $double; $i += 2 ) {
			if ( self::u16( $data, $at + 14 + $i ) < $code ) {
				continue;
			}
			$start = self::u16( $data, $at + 16 + $double + $i );
			if ( $start > $code ) {
				return 0;
			}
			$delta  = self::u16( $data, $at + 16 + 2 * $double + $i );
			$offset = self::u16( $data, $at + 16 + 3 * $double + $i );
			if ( ! $offset ) {
				return ( $code + $delta ) & 0xFFFF;
			}
			$glyph = self::u16( $data, $at + 16 + 3 * $double + $i + $offset + 2 * ( $code - $start ) );
			return $glyph ? ( $glyph + $delta ) & 0xFFFF : 0;
		}
		return 0;
	}

	private function advance( $font, $glyph ) {
		$info = $this->fonts[ $font ];
		return self::u16( $info['data'], $info['tables']['hmtx'][0] + 4 * min( $glyph, $info['metrics'] - 1 ) ) * 1000 / $info['units'];
	}

	private function outline( $font, $glyph ) {
		$info  = $this->fonts[ $font ];
		$loca  = $info['tables']['loca'][0];
		$start = $info['long'] ? self::u32( $info['data'], $loca + 4 * $glyph ) : 2 * self::u16( $info['data'], $loca + 2 * $glyph );
		$end   = $info['long'] ? self::u32( $info['data'], $loca + 4 * $glyph + 4 ) : 2 * self::u16( $info['data'], $loca + 2 * $glyph + 2 );
		return $end > $start ? substr( $info['data'], $info['tables']['glyf'][0] + $start, $end - $start ) : '';
	}

	/** Build a font file with the used letters only. Letter numbers stay the same. */
	private function subset( $font ) {
		$info  = $this->fonts[ $font ];
		$queue = array_merge( array( 0 ), array_keys( $info['used'] ) );
		$keep  = array();
		while ( $queue ) {
			$glyph = array_pop( $queue );
			if ( isset( $keep[ $glyph ] ) ) {
				continue;
			}
			$keep[ $glyph ] = $this->outline( $font, $glyph );
			// Accented letters are often put together from other letters.
			if ( strlen( $keep[ $glyph ] ) > 10 && self::u16( $keep[ $glyph ], 0 ) >= 0x8000 ) {
				$at = 10;
				do {
					$flags   = self::u16( $keep[ $glyph ], $at );
					$queue[] = self::u16( $keep[ $glyph ], $at + 2 );
					$at     += 4 + ( $flags & 1 ? 4 : 2 ) + ( $flags & 8 ? 2 : ( $flags & 0x40 ? 4 : ( $flags & 0x80 ? 8 : 0 ) ) );
				} while ( $flags & 0x20 );
			}
		}
		$glyf = '';
		$loca = '';
		for ( $i = 0; $i < $info['glyphs']; $i++ ) {
			$loca .= pack( 'N', strlen( $glyf ) );
			if ( isset( $keep[ $i ] ) ) {
				$glyf .= $keep[ $i ] . str_repeat( "\0", ( 4 - strlen( $keep[ $i ] ) % 4 ) % 4 );
			}
		}
		$loca  .= pack( 'N', strlen( $glyf ) );
		$tables = array();
		foreach ( array( 'cvt ', 'fpgm', 'glyf', 'head', 'hhea', 'hmtx', 'loca', 'maxp', 'prep' ) as $name ) {
			if ( isset( $info['tables'][ $name ] ) ) {
				$tables[ $name ] = substr( $info['data'], $info['tables'][ $name ][0], $info['tables'][ $name ][1] );
			}
		}
		$tables['glyf'] = $glyf;
		$tables['loca'] = $loca;
		$tables['head'] = substr_replace( $tables['head'], pack( 'n', 1 ), 50, 2 );

		$count = count( $tables );
		$power = (int) floor( log( $count, 2 ) );
		$file  = pack( 'Nnnnn', 0x00010000, $count, 16 * pow( 2, $power ), $power, 16 * ( $count - pow( 2, $power ) ) );
		$body  = '';
		foreach ( $tables as $name => $table ) {
			$padded = $table . str_repeat( "\0", ( 4 - strlen( $table ) % 4 ) % 4 );
			$sum    = 0;
			foreach ( str_split( $padded, 4096 ) as $piece ) {
				$sum = ( $sum + array_sum( unpack( 'N*', $piece ) ) ) & 0xFFFFFFFF;
			}
			$file .= $name . pack( 'NNN', $sum, 12 + 16 * $count + strlen( $body ), strlen( $table ) );
			$body .= $padded;
		}
		return $file . $body;
	}

	private function font_objects( $font, $first ) {
		$info   = $this->fonts[ $font ];
		$name   = 'BACHSD+DejaVuSans' . ( 'bold' === $font ? '-Bold' : '' );
		$scale  = 1000 / $info['units'];
		$widths = '';
		$map    = '';
		ksort( $info['used'] );
		foreach ( $info['used'] as $glyph => $code ) {
			$widths .= $glyph . ' [' . self::number( $this->advance( $font, $glyph ) ) . '] ';
			$map    .= sprintf( "<%04X> <%04X>\n", $glyph, $code );
		}
		// Lists of letters are limited to 100 entries each.
		$lists = '';
		foreach ( array_chunk( array_filter( explode( "\n", $map ) ), 100 ) as $chunk ) {
			$lists .= count( $chunk ) . " beginbfchar\n" . implode( "\n", $chunk ) . "\nendbfchar\n";
		}
		$box = array();
		foreach ( array( 36, 38, 40, 42 ) as $at ) {
			$box[] = (int) round( self::s16( $info['data'], $info['tables']['head'][0] + $at ) * $scale );
		}
		$ascent  = (int) round( self::s16( $info['data'], $info['tables']['hhea'][0] + 4 ) * $scale );
		$descent = (int) round( self::s16( $info['data'], $info['tables']['hhea'][0] + 6 ) * $scale );
		$file    = $this->subset( $font );
		return array(
			$first     => '<< /Type /Font /Subtype /Type0 /BaseFont /' . $name . ' /Encoding /Identity-H /DescendantFonts [' . ( $first + 1 ) . ' 0 R] /ToUnicode ' . ( $first + 4 ) . ' 0 R >>',
			$first + 1 => '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /' . $name . ' /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /FontDescriptor ' . ( $first + 2 ) . ' 0 R /CIDToGIDMap /Identity /DW 600 /W [' . trim( $widths ) . '] >>',
			$first + 2 => '<< /Type /FontDescriptor /FontName /' . $name . ' /Flags 32 /FontBBox [' . implode( ' ', $box ) . '] /ItalicAngle 0 /Ascent ' . $ascent . ' /Descent ' . $descent . ' /CapHeight 729 /StemV ' . ( 'bold' === $font ? 140 : 80 ) . ' /FontFile2 ' . ( $first + 3 ) . ' 0 R >>',
			$first + 3 => self::stream( $file, '/Length1 ' . strlen( $file ) ),
			$first + 4 => self::stream( "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n" . $lists . "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend" ),
		);
	}

	/* ---------- Small helpers ---------- */

	private static function stream( $data, $extra = '' ) {
		if ( function_exists( 'gzcompress' ) ) {
			$data   = gzcompress( $data );
			$extra .= ' /Filter /FlateDecode';
		}
		return '<< /Length ' . strlen( $data ) . ' ' . trim( $extra ) . " >>\nstream\n" . $data . "\nendstream";
	}

	private static function letters( $text ) {
		$letters = preg_split( '//u', wp_check_invalid_utf8( (string) $text, true ), -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $letters ) ? $letters : array();
	}

	/** Return the Unicode numbers of a text, with accents joined to their letters. */
	private static function codes( $text ) {
		if ( function_exists( 'normalizer_normalize' ) ) {
			$joined = normalizer_normalize( (string) $text );
			$text   = false === $joined ? $text : $joined;
		}
		$codes = array();
		foreach ( self::letters( $text ) as $letter ) {
			$bytes = array_values( unpack( 'C*', $letter ) );
			$code  = $bytes[0];
			if ( $code >= 0xF0 ) {
				$code &= 0x07;
			} elseif ( $code >= 0xE0 ) {
				$code &= 0x0F;
			} elseif ( $code >= 0xC0 ) {
				$code &= 0x1F;
			}
			foreach ( array_slice( $bytes, 1 ) as $byte ) {
				$code = ( $code << 6 ) | ( $byte & 0x3F );
			}
			$codes[] = $code < 32 ? 32 : $code;
		}
		return $codes;
	}

	private static function utf16( $text ) {
		$out = '';
		foreach ( self::codes( $text ) as $code ) {
			$out .= $code > 0xFFFF ? pack( 'nn', 0xD800 | ( ( $code - 0x10000 ) >> 10 ), 0xDC00 | ( ( $code - 0x10000 ) & 0x3FF ) ) : pack( 'n', $code );
		}
		return $out;
	}

	private static function rgb( $hex ) {
		return implode( ' ', array_map( static function ( $part ) {
			return self::number( hexdec( $part ) / 255 );
		}, str_split( ltrim( $hex, '#' ), 2 ) ) );
	}

	/** Format a number the same way in every language. */
	private static function number( $value ) {
		return rtrim( rtrim( number_format( (float) $value, 3, '.', '' ), '0' ), '.' );
	}

	private static function u16( $data, $at ) {
		return ( ord( $data[ $at ] ) << 8 ) | ord( $data[ $at + 1 ] );
	}

	private static function s16( $data, $at ) {
		$value = self::u16( $data, $at );
		return $value > 0x7FFF ? $value - 0x10000 : $value;
	}

	private static function u32( $data, $at ) {
		return ( self::u16( $data, $at ) << 16 ) | self::u16( $data, $at + 2 );
	}
}
