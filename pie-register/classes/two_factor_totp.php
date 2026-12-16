<?php
/*
	* Time-based one-time passwords (RFC 6238), as used by Google Authenticator, Microsoft Authenticator, Authy, 1Password etc.
	* 6 digits, 30-second steps, HMAC-SHA1. Secrets are Base32 (RFC 4648) text, which is what authenticator apps expect.
*/
if( ! defined( 'ABSPATH' ) ) exit;

if( ! class_exists( 'PieReg_TOTP' ) ){

	class PieReg_TOTP {

		const PERIOD	= 30;
		const DIGITS	= 6;
		const ALPHABET	= 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

		/* A new random secret: 160 bits, the size RFC 4226 recommends */
		static function new_secret(){
			return self::base32_encode( random_bytes( 20 ) );
		}

		static function base32_encode( $bin ){
			$bits = '';
			foreach( str_split( (string) $bin ) as $c ){
				$bits .= str_pad( decbin( ord( $c ) ), 8, '0', STR_PAD_LEFT );
			}
			$out = '';
			foreach( str_split( $bits, 5 ) as $chunk ){
				$out .= self::ALPHABET[ bindec( str_pad( $chunk, 5, '0' ) ) ];
			}
			return $out;
		}

		static function base32_decode( $text ){
			$text = strtoupper( preg_replace( '/[^A-Za-z2-7]/', '', (string) $text ) );
			$bits = '';
			foreach( str_split( $text ) as $c ){
				$bits .= str_pad( decbin( strpos( self::ALPHABET, $c ) ), 5, '0', STR_PAD_LEFT );
			}
			$out = '';
			foreach( str_split( $bits, 8 ) as $byte ){
				if( strlen( $byte ) === 8 ){
					$out .= chr( bindec( $byte ) );
				}
			}
			return $out;
		}

		/* The code for one time step ($counter = Unix time / 30) */
		static function code( $secret, $counter ){
			$msg	= pack( 'N2', ( $counter >> 32 ) & 0xFFFFFFFF, $counter & 0xFFFFFFFF );
			$hash	= hash_hmac( 'sha1', $msg, self::base32_decode( $secret ), true );
			$offset	= ord( $hash[19] ) & 0x0F;
			$value	= ( ( ord( $hash[ $offset ] ) & 0x7F ) << 24 ) | ( ord( $hash[ $offset + 1 ] ) << 16 ) | ( ord( $hash[ $offset + 2 ] ) << 8 ) | ord( $hash[ $offset + 3 ] );
			return str_pad( (string) ( $value % pow( 10, self::DIGITS ) ), self::DIGITS, '0', STR_PAD_LEFT );
		}

		/*
			* Check a code, allowing one step of clock drift either way.
			* Returns the matching time step (store it, and pass it back as $last so the same code cannot be used twice) or false.
		*/
		/*
			* A typed code in its only valid form: exactly DIGITS digits. Spaces are allowed (apps show "123 456"); anything else,
			* such as extra letters ("123456ab"), makes the code invalid and returns ''.
		*/
		static function clean_code( $code ){
			$code = preg_replace( '/\s+/', '', (string) $code );
			return preg_match( '/^[0-9]{' . self::DIGITS . '}$/', $code ) ? $code : '';
		}

		static function verify( $secret, $code, $last = 0, $now = null, $window = 1 ){
			$code = self::clean_code( $code );
			if( $code === '' || $secret === '' ){
				return false;
			}
			$step = (int) floor( ( $now === null ? time() : (int) $now ) / self::PERIOD );
			for( $i = -$window; $i <= $window; $i++ ){
				$counter = $step + $i;
				if( $counter > (int) $last && hash_equals( self::code( $secret, $counter ), $code ) ){
					return $counter;
				}
			}
			return false;
		}

		/* The otpauth:// link that authenticator apps read from the QR code */
		static function uri( $secret, $account, $issuer ){
			$issuer = str_replace( ':', '', (string) $issuer );
			return 'otpauth://totp/' . rawurlencode( $issuer ) . ':' . rawurlencode( (string) $account )
				. '?secret=' . $secret . '&issuer=' . rawurlencode( $issuer ) . '&algorithm=SHA1&digits=' . self::DIGITS . '&period=' . self::PERIOD;
		}
	}
}
