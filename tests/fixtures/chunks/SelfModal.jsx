import React from 'react';
import Modal from '../../../src/components/Modal';

// Stands in for NoteDialog: a lazy component that renders its own Modal.
const SelfModal = ( { onClose } ) => (
	<Modal isOpen onClose={ onClose } title="Self-owned dialog">
		<p>Self-owned dialog content loaded.</p>
	</Modal>
);

export default SelfModal;
