export interface TaskFilters {
	search?: string;
	sort?: string;
	status?: string;
	dependencyBlockedOnly?: boolean;
	project?: string | number;
	onlyMyTasks?: boolean;
	archived?: boolean;
	task_type_filter?: string;
}
