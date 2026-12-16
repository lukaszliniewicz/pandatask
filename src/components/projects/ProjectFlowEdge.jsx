import React, { memo } from "react";
import { BaseEdge, getBezierPath } from "@xyflow/react";
import { _n, sprintf } from '@wordpress/i18n';

const ProjectFlowEdge = ({
  id,
  sourceX,
  sourceY,
  targetX,
  targetY,
  sourcePosition,
  targetPosition,
  markerEnd,
  data,
  style,
}) => {
  const [regularPath, regularX, regularY] = getBezierPath({
    sourceX,
    sourceY,
    sourcePosition,
    targetX,
    targetY,
    targetPosition,
  });
  const bend = 64;
  const path = data.withinGroup
    ? `M ${sourceX} ${sourceY} C ${sourceX + bend} ${sourceY - 18}, ${
        targetX + bend
      } ${targetY + 18}, ${targetX} ${targetY}`
    : regularPath;
  return (
    <BaseEdge
      id={id}
      path={path}
      markerEnd={markerEnd}
      style={style}
      label={
        data.relations.length > 1
          ? sprintf(
              /* translators: %d: number of links between two task groups. */
              _n( '%d link', '%d links', data.relations.length, 'pandatask' ),
              data.relations.length
            )
          : undefined
      }
      labelX={data.withinGroup ? sourceX + 48 : regularX}
      labelY={data.withinGroup ? (sourceY + targetY) / 2 : regularY}
      labelBgPadding={[5, 3]}
      labelBgBorderRadius={4}
      interactionWidth={20}
    />
  );
};

export default memo(ProjectFlowEdge);
