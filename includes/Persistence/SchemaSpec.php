<?php
/**
 * What the plugin's tables must contain, read from the CREATE TABLE statements.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * Pure parsing and comparison for the schema check (no WordPress, no
 * database): the expected columns and indexes come from the same dbDelta()
 * statements that create the tables, so the check cannot drift from them.
 *
 * Schema::missing_parts() feeds it what the database reports.
 */
final class SchemaSpec {

	/**
	 * Table name, column names and index names of one dbDelta()-shaped
	 * CREATE TABLE statement.
	 *
	 * Column lines start with the column name; key lines start with
	 * PRIMARY KEY (index name "PRIMARY", as MySQL reports it), UNIQUE KEY,
	 * KEY or INDEX followed by the index name.
	 *
	 * @param string $statement CREATE TABLE statement.
	 * @return array{table: string, columns: string[], indexes: string[]}
	 * @throws \InvalidArgumentException When the statement is not a CREATE TABLE statement.
	 */
	public static function parse( string $statement ): array {
		if ( 1 !== preg_match( '/^\s*CREATE TABLE\s+`?([A-Za-z0-9_$]+)`?\s*\(/i', $statement, $match ) ) {
			throw new \InvalidArgumentException( 'Not a CREATE TABLE statement.' );
		}

		$spec  = array(
			'table'   => $match[1],
			'columns' => array(),
			'indexes' => array(),
		);
		$lines = preg_split( '/\R/', $statement );

		foreach ( false === $lines ? array() : array_slice( $lines, 1 ) as $line ) {
			$line = trim( $line );
			if ( '' === $line || ')' === $line[0] ) {
				continue;
			}

			if ( 1 === preg_match( '/^PRIMARY\s+KEY\b/i', $line ) ) {
				$spec['indexes'][] = 'PRIMARY';
			} elseif ( 1 === preg_match( '/^(?:UNIQUE\s+(?:KEY|INDEX)|KEY|INDEX|FULLTEXT\s+(?:KEY|INDEX)|SPATIAL\s+(?:KEY|INDEX))\s+`?([A-Za-z0-9_$]+)`?\s*\(/i', $line, $key ) ) {
				$spec['indexes'][] = $key[1];
			} elseif ( 1 === preg_match( '/^`?([A-Za-z0-9_$]+)`?\s+[a-z]/i', $line, $column ) ) {
				$spec['columns'][] = $column[1];
			}
		}

		return $spec;
	}

	/**
	 * Expected parts of every table, keyed by full table name.
	 *
	 * @param string[] $statements CREATE TABLE statements.
	 * @return array<string, array{columns: string[], indexes: string[]}>
	 */
	public static function parse_all( array $statements ): array {
		$expected = array();
		foreach ( $statements as $statement ) {
			$spec                       = self::parse( $statement );
			$expected[ $spec['table'] ] = array(
				'columns' => $spec['columns'],
				'indexes' => $spec['indexes'],
			);
		}

		return $expected;
	}

	/**
	 * What one existing table lacks, as readable labels
	 * ("table.column" for a column, "table index name" for an index).
	 * Names are compared case-insensitively, as MySQL does.
	 *
	 * @param string                                      $table   Full table name.
	 * @param array{columns: string[], indexes: string[]} $spec    Expected parts.
	 * @param string[]                                    $columns Column names the database reports.
	 * @param string[]                                    $indexes Index names the database reports (one per index column is fine).
	 * @return string[]
	 */
	public static function missing( string $table, array $spec, array $columns, array $indexes ): array {
		$have_columns = array_map( 'strtolower', array_map( 'strval', $columns ) );
		$have_indexes = array_map( 'strtolower', array_map( 'strval', $indexes ) );
		$missing      = array();

		foreach ( $spec['columns'] as $column ) {
			if ( ! in_array( strtolower( $column ), $have_columns, true ) ) {
				$missing[] = $table . '.' . $column;
			}
		}
		foreach ( $spec['indexes'] as $index ) {
			if ( ! in_array( strtolower( $index ), $have_indexes, true ) ) {
				$missing[] = $table . ' index ' . $index;
			}
		}

		return $missing;
	}

	/**
	 * The labels of missing() / Schema::missing_parts() that block the
	 * plugin: a missing table or column. A missing index only makes some
	 * queries slower, so it is not blocking.
	 *
	 * @param string[] $missing Labels ("table", "table.column", "table index name").
	 * @return string[]
	 */
	public static function blocking( array $missing ): array {
		return array_values(
			array_filter(
				$missing,
				static function ( string $label ): bool {
					return false === strpos( $label, ' index ' );
				}
			)
		);
	}
}
