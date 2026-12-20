import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

export interface Column< T > {
	key: string;
	label: string;
	render: ( row: T ) => React.ReactNode;
	/** Server-side sort key, if sortable. */
	sort?: string;
	numeric?: boolean;
}

interface Props< T > {
	caption: string;
	columns: Column< T >[];
	rows: T[];
	rowKey: ( row: T ) => string;
	orderby?: string;
	order?: 'asc' | 'desc';
	onSort?: ( key: string, order: 'asc' | 'desc' ) => void;
	page?: number;
	perPage?: number;
	total?: number;
	onPage?: ( page: number ) => void;
	empty?: string;
}

/**
 * Accessible table with server-side sorting and pagination.
 */
export function DataTable< T >( {
	caption,
	columns,
	rows,
	rowKey,
	orderby,
	order = 'desc',
	onSort,
	page = 1,
	perPage = 25,
	total,
	onPage,
	empty,
}: Props< T > ): JSX.Element {
	const pages =
		total !== undefined ? Math.max( 1, Math.ceil( total / perPage ) ) : 1;
	return (
		<div className="latency-pilot-table-wrap">
			<table className="latency-pilot-table">
				<caption className="screen-reader-text">{ caption }</caption>
				<thead>
					<tr>
						{ columns.map( ( c ) => {
							const active = c.sort && c.sort === orderby;
							let ariaSort:
								| 'ascending'
								| 'descending'
								| undefined;
							if ( active ) {
								ariaSort =
									order === 'asc'
										? 'ascending'
										: 'descending';
							}
							return (
								<th
									key={ c.key }
									scope="col"
									aria-sort={ ariaSort }
									className={
										c.numeric ? 'is-num' : undefined
									}
								>
									{ c.sort && onSort ? (
										<button
											type="button"
											className="latency-pilot-sort"
											onClick={ () =>
												onSort(
													c.sort as string,
													active && order === 'desc'
														? 'asc'
														: 'desc'
												)
											}
										>
											{ c.label }
											<span aria-hidden="true">
												{ active &&
													( order === 'asc'
														? ' ▲'
														: ' ▼' ) }
											</span>
										</button>
									) : (
										c.label
									) }
								</th>
							);
						} ) }
					</tr>
				</thead>
				<tbody>
					{ rows.length === 0 && (
						<tr>
							<td
								colSpan={ columns.length }
								className="latency-pilot-empty"
							>
								{ empty ??
									__(
										'No data for this range yet.',
										'latency-pilot'
									) }
							</td>
						</tr>
					) }
					{ rows.map( ( r ) => (
						<tr key={ rowKey( r ) }>
							{ columns.map( ( c ) => (
								<td
									key={ c.key }
									className={
										c.numeric ? 'is-num' : undefined
									}
								>
									{ c.render( r ) }
								</td>
							) ) }
						</tr>
					) ) }
				</tbody>
			</table>
			{ onPage && pages > 1 && (
				<nav
					className="latency-pilot-pager"
					aria-label={ __( 'Pagination', 'latency-pilot' ) }
				>
					<Button
						variant="secondary"
						size="compact"
						disabled={ page <= 1 }
						onClick={ () => onPage( page - 1 ) }
					>
						{ __( 'Previous', 'latency-pilot' ) }
					</Button>
					<span>
						{ sprintf(
							/* translators: 1: current page, 2: total pages, 3: total rows */
							__(
								'Page %1$d of %2$d (%3$d rows)',
								'latency-pilot'
							),
							page,
							pages,
							total ?? 0
						) }
					</span>
					<Button
						variant="secondary"
						size="compact"
						disabled={ page >= pages }
						onClick={ () => onPage( page + 1 ) }
					>
						{ __( 'Next', 'latency-pilot' ) }
					</Button>
				</nav>
			) }
		</div>
	);
}
