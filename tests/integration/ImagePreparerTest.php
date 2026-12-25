<?php
/**
 * Image preparation.
 *
 * @package BrainAltText\Tests
 */

namespace BrainAltText\Tests;

use BrainAltText\Image_Preparer;

require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
require_once ABSPATH . WPINC . '/class-wp-image-editor-gd.php';

/** Editor that keeps the source bytes, like Imagick does with metadata when nothing is resized. */
class Copying_Editor extends \WP_Image_Editor_GD {
	public function save( $destfilename = null, $mime_type = null ) {
		copy( $this->file, $destfilename );
		return array( 'path' => $destfilename );
	}
}

class ImagePreparerTest extends TestCase {

	const LIMIT = 2 * MB_IN_BYTES;

	private function assert_error( string $code, $error ): void {
		$this->assertWPError( $error );
		$this->assertSame( 'brain_alt_text_' . $code, $error->get_error_code() );
		$this->assertStringNotContainsString( ABSPATH, $error->get_error_message() );
	}

	private function temp_files(): array {
		return glob( get_temp_dir() . 'brain-alt-text-*' );
	}

	public function test_large_image_is_reduced_and_original_kept() {
		$id     = $this->attach( 'big.jpg', $this->image( 'jpeg', 2000, 1000 ), 'image/jpeg' );
		$before = hash_file( 'sha256', get_attached_file( $id ) );
		$image  = ( new Image_Preparer() )->prepare( $id, self::LIMIT );
		$size   = getimagesizefromstring( $image->bytes );

		$this->assertSame( array( 1024, 512 ), array( $size[0], $size[1] ) );
		$this->assertSame( 'image/jpeg', $size['mime'] );
		$this->assertSame( $before, $image->fingerprint );
		$this->assertSame( $before, hash_file( 'sha256', get_attached_file( $id ) ) );
		$this->assertSame( array(), $this->temp_files() );
	}

	public function test_transparency_is_kept() {
		foreach ( array( 'png', 'webp' ) as $format ) {
			$id    = $this->attach( "logo.$format", $this->image( $format ), "image/$format" );
			$image = ( new Image_Preparer() )->prepare( $id, self::LIMIT );
			$this->assertSame( 'image/png', $image->mime_type );
			$gd = imagecreatefromstring( $image->bytes );
			$this->assertSame( 127, imagecolorsforindex( $gd, imagecolorat( $gd, 190, 50 ) )['alpha'], $format );
		}
	}

	public function test_metadata_is_removed_even_when_the_editor_keeps_it() {
		add_filter( 'wp_image_editors', static fn() => array( Copying_Editor::class ) );
		$segment = static fn( string $marker, string $data ) => "\xFF" . $marker . pack( 'n', strlen( $data ) + 2 ) . $data;
		$jpeg    = $this->image( 'jpeg' );
		$jpeg    = "\xFF\xD8" . $segment( "\xE1", "http://ns.adobe.com/xap/1.0/\0GPS-SECRET" ) . $segment( "\xED", 'IPTC-SECRET' ) . $segment( "\xFE", 'COMMENT-SECRET' ) . substr( $jpeg, 2 ) . 'TRAILER-SECRET';
		$png     = $this->image( 'png' );
		$text    = "Comment\0PNG-SECRET";
		$png     = substr( $png, 0, 33 ) . pack( 'N', strlen( $text ) ) . 'tEXt' . $text . pack( 'N', crc32( 'tEXt' . $text ) ) . substr( $png, 33 );

		foreach ( array(
			'jpeg' => $jpeg,
			'png'  => $png,
		) as $format => $bytes ) {
			$this->assertStringContainsString( 'SECRET', $bytes );
			$image = ( new Image_Preparer() )->prepare( $this->attach( "photo.$format", $bytes, "image/$format" ), self::LIMIT );
			$this->assertNotWPError( $image );
			$this->assertStringNotContainsString( 'SECRET', $image->bytes );
			$this->assertNotFalse( imagecreatefromstring( $image->bytes ) );
		}
	}

	public function test_result_respects_the_byte_limit() {
		$gd = imagecreatetruecolor( 1000, 1000 );
		mt_srand( 1 );
		for ( $i = 0; $i < 1000000; $i++ ) {
			imagesetpixel( $gd, $i % 1000, intdiv( $i, 1000 ), mt_rand( 0, 0xFFFFFF ) );
		}
		ob_start();
		imagepng( $gd, null, 1 );
		$id = $this->attach( 'noise.png', ob_get_clean(), 'image/png' );

		$image = ( new Image_Preparer() )->prepare( $id, self::LIMIT );
		$this->assertLessThanOrEqual( self::LIMIT, strlen( $image->bytes ) );
		$this->assertLessThan( 1000, getimagesizefromstring( $image->bytes )[0] );
		$this->assert_error( 'image_too_large', ( new Image_Preparer() )->prepare( $id, 100 * KB_IN_BYTES ) );
		$this->assertSame( array(), $this->temp_files() );
	}

	public function test_unusable_files_are_skipped() {
		$preparer = new Image_Preparer();
		$png      = $this->image( 'png' );
		$webp     = 'RIFF' . pack( 'V', 22 ) . 'WEBPVP8X' . pack( 'V', 10 ) . "\x02\0\0\0\x0F\0\0\x0F\0\0";
		$cases    = array(
			array( 'unsupported_type', $this->attach( 'fake.jpg', '<?php echo 1;', 'image/jpeg' ) ),
			array( 'unreadable_image', $this->attach( 'cut.jpg', substr( $this->image( 'jpeg' ), 0, 40 ), 'image/jpeg' ) ),
			array( 'animated_image', $this->attach( 'moving.png', substr( $png, 0, 33 ) . pack( 'N', 8 ) . 'acTL' . str_repeat( "\0", 12 ) . substr( $png, 33 ), 'image/png' ) ),
			array( 'animated_image', $this->attach( 'moving.webp', $webp, 'image/webp' ) ),
			array( 'image_too_large', $this->attach( 'bomb.png', substr_replace( $png, pack( 'NN', 30000, 30000 ), 16, 8 ), 'image/png' ) ),
		);
		foreach ( $cases as list( $code, $id ) ) {
			$this->assert_error( $code, $preparer->prepare( $id, self::LIMIT ) );
		}
	}

	public function test_only_local_files_in_uploads_are_read() {
		$preparer = new Image_Preparer();
		$id       = $this->attach( 'a.jpg', $this->image(), 'image/jpeg' );
		$outside  = get_temp_dir() . 'outside-' . wp_generate_password( 8, false ) . '.jpg';
		file_put_contents( $outside, $this->image() );

		update_post_meta( $id, '_wp_attached_file', $outside );
		$this->assert_error( 'file_outside_uploads', $preparer->prepare( $id, self::LIMIT ) );

		$link = wp_get_upload_dir()['path'] . '/link.jpg';
		symlink( $outside, $link );
		update_attached_file( $id, $link );
		$this->assert_error( 'file_outside_uploads', $preparer->prepare( $id, self::LIMIT ) );
		unlink( $link );
		unlink( $outside );

		foreach ( array( 'https://example.com/a.jpg', 'gone.jpg', '' ) as $path ) {
			update_post_meta( $id, '_wp_attached_file', $path );
			$this->assert_error( 'file_missing', $preparer->prepare( $id, self::LIMIT ) );
		}
		$this->assertSame( array(), $this->http_requests );
	}
}
