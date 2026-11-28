<?php
/** The stored-data names of a release build, for tests that load plugin classes without the plugin's main file. */
foreach ( array(
	'ACECRAWL_META_PREFIX'            => '_acecrawl_',
	'ACECRAWL_USER_META_PREFIX'       => 'acecrawl_',
	'ACECRAWL_TABLE_PREFIX'           => 'acecrawl_',
	'ACECRAWL_RETENTION_TABLE_PREFIX' => 'acecrawl_retention_',
	'ACECRAWL_PLAN_POST_TYPE'         => 'acecrawl_plan',
	'ACECRAWL_REST_NAMESPACE'         => 'acecrawl/v1',
) as $acecrawl_test_name => $acecrawl_test_value ) {
	defined( $acecrawl_test_name ) || define( $acecrawl_test_name, $acecrawl_test_value );
}
