<?php
/** Dependency-light checks of the hierarchy ID boundary. */
class WP_Error {
    private $code;
    private $data;

    public function __construct( $code, $message = '', $data = array() ) {
        $this->code = $code;
        $this->data = $data;
    }
    public function get_error_code() {
        return $this->code;
    }
    public function get_error_data() {
        return $this->data;
    }
}
function is_wp_error( $value ) {
    return $value instanceof WP_Error;
}
if ( ! function_exists( '__' ) ) {
    function __( $text, $domain = null ) { unset( $domain ); return $text; }
}
function ph_check( $condition, $message ) {
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
}
require dirname( __DIR__ ) . '/src/Domain/Project/ProjectHierarchy.php';

use Pandatask\Domain\Project\ProjectHierarchy;

ph_check( null === ProjectHierarchy::normalizeParentId( null ), 'Null root rejected.' );
foreach ( array( 1, 99, '1', '99', '01', '00099' ) as $value ) {
    $result = ProjectHierarchy::normalizeParentId( $value );
    ph_check( is_int( $result ) && (int) $value === $result, 'Valid ID was not normalized.' );
}
foreach ( array( 0, -1, 1.5, true, false, '0', '000', '-1', '+1', '1.5', ' 1', '1 ', 'abc', array( 1 ), new stdClass(), (string) PHP_INT_MAX . '0' ) as $value ) {
    $result = ProjectHierarchy::normalizeParentId( $value );
    ph_check( is_wp_error( $result ), 'Invalid ID was accepted: ' . var_export( $value, true ) );
    ph_check( 'invalid_parent_project' === $result->get_error_code() && 422 === $result->get_error_data()['status'], 'Invalid ID error contract changed.' );
}
echo "PROJECT HIERARCHY BACKEND PASS\n";
