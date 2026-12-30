<?php

return [
    // How long after posting the author may still edit or delete a message (staff may always delete)
    'edit_minutes' => (int) env('SCHEDULE_MESSAGE_EDIT_MINUTES', 15),

    // Longest message accepted
    'max_length' => (int) env('SCHEDULE_MESSAGE_MAX_LENGTH', 2000),

    // Longest a day notice may last, in days (DayBoard)
    'notice_max_days' => (int) env('DAY_NOTICE_MAX_DAYS', 31),
];
