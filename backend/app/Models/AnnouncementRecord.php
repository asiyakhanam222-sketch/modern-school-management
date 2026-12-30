<?php

namespace App\Models;

class AnnouncementRecord extends SchoolRecord
{
    public static function definitions(): array
    {
        $crud = ['add', 'edit', 'delete'];
        $name = ['Name', 'required|string|max:80'];
        $note = ['Note', 'nullable|string|max:250'];
        $date = ['Date', 'required|date_format:Y-m-d'];

        return [

            'announcements' => ['send_notification', 'notice_board', ['title' => ['Title', 'required|string|max:50'], 'message' => ['Announcement', 'required|string|max:8000'], 'publish_date' => ['Publish on', 'required|date_format:Y-m-d'], 'visible_student' => ['Students', 'required|string', 'visibility'], 'visible_parent' => ['Parents', 'required|string', 'visibility'], 'visible_staff' => ['All staff roles', 'required|string', 'visibility']], false, $crud],
        ];
    }
}
