import React from 'react';
import {
	formatWorkLogRange,
	WORK_LOG_RANGE_PRESETS,
} from '../../workLogUiModel.mjs';
import Icon from '../Icon';
import DateField from '../ui/DateField';
import Field from '../ui/Field';
import { Menu, MenuItem } from '../ui';
import Button from '../ui/Button';
import { __ } from '@wordpress/i18n';

const WorkLogToolbar = ( {
	startDate,
	endDate,
	preset,
	onPresetChange,
	onStartDateChange,
	onEndDateChange,
	onExportCsv,
	onPrint,
	canExport,
	exportBusy = false,
} ) => {
	const presetLabel =
		WORK_LOG_RANGE_PRESETS.find( ( option ) => option.value === preset )
			?.label || __( 'Date range', 'pandatask' );

	return (
		<div className="pandat69-work-toolbar" aria-label={__( 'Work log controls', 'pandatask' )}>
			<div className="pandat69-work-toolbar-summary">
				<span className="pandat69-work-toolbar-icon" aria-hidden="true">
					<Icon name="calendar" size={ 17 } />
				</span>
				<span>
					<small>{__( 'Showing', 'pandatask' )}</small>
					<strong>{ formatWorkLogRange( startDate, endDate ) }</strong>
				</span>
			</div>

			<div className="pandat69-work-toolbar-actions">
				<Menu
					label={__( 'Date range', 'pandatask' )}
					trigger={ (
						<Button
							 className="pandat69-compact-control"
						>
							<Icon name="calendar" size={ 16 } />
							<span>{ presetLabel }</span>
							<Icon name="chevron-down" size={ 14 } />
						</Button>
					) }
				>
					<p className="pandat69-ui-menu-heading">{__( 'Date range', 'pandatask' )}</p>
					{ WORK_LOG_RANGE_PRESETS.map( ( option ) => (
						<MenuItem
							key={ option.value }
							checked={ option.value === preset }
							onClick={ () => onPresetChange( option.value ) }
						>
							{ option.label }
						</MenuItem>
					) ) }
				</Menu>

				<Menu
					label={__( 'Export', 'pandatask' )}
					align="end"
					trigger={ (
						<Button
							 className="pandat69-compact-control"
							disabled={ exportBusy }
						>
							<Icon name="download" size={ 16 } />
							<span>{ exportBusy ? __( 'Preparing…', 'pandatask' ) : __( 'Export', 'pandatask' ) }</span>
							<Icon name="chevron-down" size={ 14 } />
						</Button>
					) }
				>
					<p className="pandat69-ui-menu-heading">{__( 'Export this period', 'pandatask' )}</p>
					<MenuItem
						icon="download"
						hint={__( 'All matching entries, not just loaded ones', 'pandatask' )}
						disabled={ ! canExport }
						onClick={ onExportCsv }
					>
						{__( 'Download CSV', 'pandatask' )}
					</MenuItem>
					<MenuItem
						icon="printer"
						hint={__( 'Summary and entries currently on screen', 'pandatask' )}
						onClick={ onPrint }
					>
						{__( 'Print current view', 'pandatask' )}
					</MenuItem>
				</Menu>
			</div>

			{ preset === 'custom' && (
				<div className="pandat69-work-custom-range">
					<Field label={__( 'From', 'pandatask' )}>
						<DateField
							value={ startDate }
							max={ endDate }
							onChange={ ( event ) =>
								onStartDateChange( event.target.value )
							}
						/>
					</Field>
					<Field label={__( 'To', 'pandatask' )}>
						<DateField
							value={ endDate }
							min={ startDate }
							onChange={ ( event ) =>
								onEndDateChange( event.target.value )
							}
						/>
					</Field>
				</div>
			) }
		</div>
	);
};

export default WorkLogToolbar;
