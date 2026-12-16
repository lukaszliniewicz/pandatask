import React from 'react';
import Icon from './Icon';
import Button from './ui/Button';
import { __ } from '@wordpress/i18n';

const DependencyFilter = ({ active, onChange }) => (
    <Button className="pandat69-dependency-filter"
        aria-pressed={Boolean(active)} aria-label={__( 'Show only tasks waiting on another task', 'pandatask' )}
        title={__( 'Show only tasks waiting on another task', 'pandatask' )}
        onClick={() => onChange(!active)}>
        <Icon name="circle-alert" size={16} /><span className="pandat69-tool-label">{__( 'Waiting on', 'pandatask' )}</span>
    </Button>
);

export default DependencyFilter;
