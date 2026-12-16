-- Refresh rotation is a one-way server operation. Persist the uncertainty
-- before transmitting a predecessor token, so a crash or vault-store failure
-- cannot automatically replay a consumed predecessor on the next start.
ALTER TABLE delivery_metadata
    ADD COLUMN pairing_generation INTEGER NOT NULL DEFAULT 1 CHECK (pairing_generation >= 1);

ALTER TABLE delivery_metadata
    ADD COLUMN rotation_state TEXT NOT NULL DEFAULT 'clean' CHECK (rotation_state IN ('clean', 'in_doubt'));
