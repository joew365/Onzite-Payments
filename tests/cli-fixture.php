<?php
// Only loaded in isolated PHPUnit processes. Capture WP-CLI output and turn exits into exceptions.
define( 'WP_CLI', true );

final class WP_CLI {
	public static array $commands = array();
	public static array $output = array();
	public static array $config = array();

	public static function add_command( string $name, callable $callback, array $options = array() ): void {
		self::$commands[ $name ] = $callback;
	}

	public static function get_config( string $key ): mixed {
		return self::$config[ $key ] ?? null;
	}

	public static function line( string $message ): void {
		self::$output[] = $message;
	}

	public static function error( string $message ): never {
		self::$output[] = $message;
		self::halt( 1 );
	}

	public static function halt( int $code ): never {
		throw new CliExit( '', $code );
	}
}

final class CliExit extends RuntimeException {}
