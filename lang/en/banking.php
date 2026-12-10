<?php

return [
    'h2h_self_approval_forbidden' => 'The preparer cannot approve their own H2H disbursement batch.',
    'h2h_batch_not_draft' => 'Only draft H2H disbursement batches can be approved.',
    'h2h_batch_not_approved' => 'Only approved H2H disbursement batches can be exported.',
    'h2h_batch_not_exported' => 'The H2H disbursement batch has not been exported yet.',
    'h2h_batch_not_cancellable' => 'Only draft or approved H2H disbursement batches can be cancelled.',
    'h2h_file_missing' => 'The generated bank instruction file is missing from private storage.',
    'h2h_driver_not_registered' => 'The bank disbursement export driver :driver is not registered.',
    'h2h_payment_not_found' => 'One or more selected AP payments were not found.',
    'h2h_payment_not_confirmed' => 'Only confirmed AP payments can be included in an H2H disbursement batch.',
    'h2h_payment_currency_mismatch' => 'All selected AP payments must share the same currency.',
    'h2h_payment_account_mismatch' => 'All selected AP payments must use the selected source bank account.',
    'h2h_payment_company_mismatch' => 'All selected AP payments must belong to the active company.',
    'h2h_payment_already_batched' => 'One or more selected AP payments are already included in an active H2H disbursement batch.',
    'h2h_payment_amount_invalid' => 'AP payment amounts must be positive.',
];
