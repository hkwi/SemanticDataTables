<?php

namespace SMWDataTables\Tests\DataTables;

use PHPUnit\Framework\TestCase;
use SMW\Query\PrintRequest;
use SMWDataTables\DataTables\DataTablesRequest;
use SMWDataTables\DataTables\SearchBuilderConditionBuilder;
use SMWDataTables\DataTables\SearchBuilderMatcher;

/**
 * @covers \SMWDataTables\DataTables\DataTablesRequest
 * @covers \SMWDataTables\DataTables\SearchBuilderConditionBuilder
 * @covers \SMWDataTables\DataTables\SearchBuilderMatcher
 * @group semanticdatatables
 */
class SearchBuilderOperatorsTest extends TestCase {

	private const CONTEXT = [
		'printouts' => [ [ 'mode' => PrintRequest::PRINT_PROP, 'propertyKey' => 'Sample value' ] ],
	];

	public function testBundledOperatorsBuildAskConditions(): void {
		$cases = [
			[ '=', 'string', [ 'Sample' ], '[[Sample value::Sample]]' ],
			[ '!=', 'string', [ 'Sample' ], '[[Sample value::!Sample]]' ],
			[ 'starts', 'string', [ 'Sample' ], '[[Sample value::~Sample*]]' ],
			[ '!starts', 'string', [ 'Sample' ], '[[Sample value::!~Sample*]]' ],
			[ '!contains', 'string', [ 'Sample' ], '[[Sample value::!~*Sample*]]' ],
			[ 'ends', 'string', [ 'Sample' ], '[[Sample value::~*Sample]]' ],
			[ '!ends', 'string', [ 'Sample' ], '[[Sample value::!~*Sample]]' ],
			[ 'null', 'string', [], null ],
			[ '!null', 'string', [], '[[Sample value::+]]' ],
			[ '<', 'num', [ 10 ], '[[Sample value::<<10]]' ],
			[ '<=', 'num', [ 10 ], '[[Sample value::≤10]]' ],
			[ '>', 'num', [ -10 ], '[[Sample value::>>-10]]' ],
			[ '>=', 'num', [ 0 ], '[[Sample value::≥0]]' ],
			[ 'between', 'num', [ 10, 2 ], "[[Sample value::≥2]]\n[[Sample value::≤10]]" ],
			[ '<', 'date', [ '2001-04-02' ], '[[Sample value::<<2001-04-02]]' ],
			[ '>', 'date', [ '2001-04-02' ], '[[Sample value::>>2001-04-02]]' ],
			[ 'between', 'date', [ '2001-05-01', '2001-04-02' ],
				"[[Sample value::≥2001-04-02]]\n[[Sample value::≤2001-05-01]]" ],
			[ '!between', 'date', [ '2001-04-02', '2001-04-04' ], null ],
		];

		foreach ( $cases as [ $operator, $type, $values, $expected ] ) {
			$criterion = $this->criterion( $operator, $type );
			foreach ( $values as $index => $value ) {
				$criterion['value' . ( $index + 1 )] = $value;
			}
			$builder = new SearchBuilderConditionBuilder( self::CONTEXT, $this->request( $criterion ) );
			$this->assertSame( $expected, $builder->conditions(), "$type $operator" );
		}
	}

	public function testRowFallbackMatchesTextNumbersAndDates(): void {
		$cases = [
			[ '=', 'string', [ 'Sample' ], 'Sample', 'Other' ],
			[ '!starts', 'string', [ 'Sample' ], 'Other', 'Sample entry' ],
			[ '=', 'num-fmt', [ 1200 ], '1,200.00', '1,201' ],
			[ '!=', 'num', [ 0 ], '-2.5', '0.0' ],
			[ '<', 'num', [ 10 ], '2', '10' ],
			[ '>=', 'num', [ 10 ], '10', '2' ],
			[ '!between', 'num', [ 10, 2 ], '-1', '10' ],
			[ '<', 'date', [ '2001-04-02' ], '2001-04-01', '2001-04-02' ],
			[ '>', 'date', [ '2001-04-02' ], '2001-04-03', '2001-04-02' ],
			[ '=', 'moment-DD MMM YYYY', [ '2001-04-02' ], '02 Apr 2001', '2001-04-03' ],
			[ '!between', 'date', [ '2001-04-04', '2001-04-02' ], '2001-04-01', '2001-04-04' ],
		];

		foreach ( $cases as [ $operator, $type, $values, $matching, $different ] ) {
			$criterion = $this->criterion( $operator, $type ) + [ 'value' => $values ];
			$matcher = new SearchBuilderMatcher( self::CONTEXT, $this->request( $criterion ) );
			$this->assertTrue( $matcher->matches( [ [ 'filter' => $matching ] ] ), "$type $operator" );
			$this->assertFalse( $matcher->matches( [ [ 'filter' => $different ] ] ), "$type $operator" );
		}
	}

	public function testEmptyAndNotEmptyUseTheFilterValueAcrossTypes(): void {
		$blank = [ [ 'display' => '&nbsp;', 'filter' => '' ] ];
		foreach ( [ 'string' => 'Sample', 'num' => '0', 'date' => '2001-04-02' ] as $type => $value ) {
			$filled = [ [ 'filter' => $value ] ];
			$empty = new SearchBuilderMatcher(
				self::CONTEXT, $this->request( $this->criterion( 'null', $type ) )
			);
			$notEmpty = new SearchBuilderMatcher(
				self::CONTEXT, $this->request( $this->criterion( '!null', $type ) )
			);
			$this->assertTrue( $empty->matches( $blank ) );
			$this->assertFalse( $empty->matches( $filled ) );
			$this->assertFalse( $notEmpty->matches( $blank ) );
			$this->assertTrue( $notEmpty->matches( $filled ) );
		}
	}

	public function testDateFallbackComparesTheLocalCalendarDay(): void {
		$timezone = date_default_timezone_get();
		date_default_timezone_set( 'Asia/Tokyo' );
		try {
			$criterion = $this->criterion( '=', 'date' ) + [ 'value1' => '2001-04-02' ];
			$matcher = new SearchBuilderMatcher( self::CONTEXT, $this->request( $criterion ) );
			$this->assertTrue( $matcher->matches( [ '2001-04-02 20:00' ] ) );
			$this->assertFalse( $matcher->matches( [ '2001-04-01 20:00' ] ) );
		} finally {
			date_default_timezone_set( $timezone );
		}
	}

	public function testNestedOrDoesNotTreatUnknownOperatorsAsMatches(): void {
		$request = $this->request( [
			'logic' => 'OR',
			'criteria' => [
				$this->criterion( 'unknown', 'string' ),
				$this->criterion( '=', 'string' ) + [ 'value1' => 'Sample' ],
			],
		] );
		$builder = new SearchBuilderConditionBuilder( self::CONTEXT, $request );
		$matcher = new SearchBuilderMatcher( self::CONTEXT, $request );
		$this->assertNull( $builder->conditions() );
		$this->assertTrue( $matcher->matches( [ 'Sample' ] ) );
		$this->assertFalse( $matcher->matches( [ 'Other' ] ) );
	}

	private function criterion( string $operator, string $type ): array {
		return [ 'origData' => 0, 'condition' => $operator, 'type' => $type ];
	}

	private function request( array $criterion ): DataTablesRequest {
		return DataTablesRequest::fromArray( [
			'searchBuilder' => [ 'logic' => 'AND', 'criteria' => [ $criterion ] ],
		] );
	}
}
