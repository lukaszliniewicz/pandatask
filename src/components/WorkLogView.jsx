import React, { useState } from 'react';
import Icon from './Icon';
import WorkLogExplorer from './work/WorkLogExplorer';
import WorkLogSharingDialog from './work/WorkLogSharingDialog';
import Button from './ui/Button';
import { __ } from '@wordpress/i18n';

const WorkLogView = ({
	onLogWork,
	onManageWorkTypes,
	onOpenTask,
	initialView = 'log',
}) => {
	const [sharingOpen, setSharingOpen] = useState(false);
	return (
		<section className="pandat69-work-log">
			<header className="pandat69-work-log-header">
				<div className="pandat69-work-log-heading">
					<h2>{__( 'Work log', 'pandatask' )}</h2>
				</div>
				<div className="pandat69-work-log-primary-actions">
					<Button
						onClick={() => setSharingOpen(true)}
					>
						<Icon name="share" size={17} />{' '}{__( 'Sharing', 'pandatask' )}
					</Button>
					{onManageWorkTypes && (
						<Button
							onClick={onManageWorkTypes}
						>
							<Icon name="tags" size={17} />{' '}{__( 'Work types', 'pandatask' )}
						</Button>
					)}
					{onLogWork && (
						<Button variant="primary"
							onClick={() => onLogWork()}
						>
							<Icon name="clock" size={17} />{' '}{__( 'Log work', 'pandatask' )}
						</Button>
					)}
				</div>
			</header>
			<WorkLogExplorer
				initialView={initialView}
				onLogWork={onLogWork}
				onOpenTask={onOpenTask}
			/>
			<WorkLogSharingDialog
				isOpen={sharingOpen}
				onClose={() => setSharingOpen(false)}
			/>
		</section>
	);
};

export default WorkLogView;
