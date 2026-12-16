<?php
/** Check narrow WordPress analyzer contracts with accepted and rejected arguments. */

$root = dirname( __DIR__ );
$scratch = sys_get_temp_dir() . '/pandatask-phpstan-' . bin2hex( random_bytes( 8 ) );
mkdir( $scratch, 0700 );
$fixture = $scratch . '/arguments.php';
file_put_contents( $fixture, <<<'PHP'
<?php
esc_attr( 'safe' );
esc_attr( 42 );
esc_attr( 0 );
add_settings_section( 'empty', '', null, 'contract' );
add_settings_section( 'callable', '', '__return_false', 'contract' );
esc_attr( array() );
esc_attr( new \stdClass() );
add_settings_section( 'bad', '', 42, 'contract' );
add_settings_section( 'missing', '', 'pandatask_missing_callback', 'contract' );
PHP
);

try {
    $process = proc_open(
        array( PHP_BINARY, $root . '/vendor/bin/phpstan', 'analyse', '--configuration=' . $root . '/phpstan.neon.dist', '--level=5', '--memory-limit=1G', '--error-format=json', '--no-progress', $fixture ),
        array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
        $pipes,
        $root
    );
    if ( ! is_resource( $process ) ) {
        throw new RuntimeException( 'Could not start the analyzer contract check.' );
    }
    fclose( $pipes[0] );
    $stdout = stream_get_contents( $pipes[1] );
    $stderr = stream_get_contents( $pipes[2] );
    fclose( $pipes[1] );
    fclose( $pipes[2] );
    $status = proc_close( $process );
    $report = json_decode( $stdout, true, 512, JSON_THROW_ON_ERROR );
    if ( 1 !== $status || ! empty( $report['errors'] ) ) {
        throw new RuntimeException( 'Expected only the four invalid argument findings: ' . $stderr . $stdout );
    }
    $messages = array_merge( ...array_map( static fn( $file ) => $file['messages'], array_values( $report['files'] ) ) );
    $lines = array_column( $messages, 'line' );
    sort( $lines );
    if ( array( 7, 8, 9, 10 ) !== $lines || array( 'argument.type' ) !== array_values( array_unique( array_column( $messages, 'identifier' ) ) ) ) {
        throw new RuntimeException( 'Accepted WordPress arguments were rejected or invalid arguments escaped checking: ' . $stdout );
    }
    echo "WordPress analyzer contracts: accepted integers/null callback; rejected arrays, objects and invalid callbacks.\n";
} finally {
    unlink( $fixture );
    rmdir( $scratch );
}
