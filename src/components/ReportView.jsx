import React from 'react';
import TaskReportView from './TaskReportView';

// The board Report tab is the task report (D3). The report on time is the
// Work report tab inside the personal work log, so there is no second
// switch (and no second route) to the same screen here.
const ReportView = (props) => (
	<div className="pandat69-reports">
		<TaskReportView {...props} />
	</div>
);

export default ReportView;
