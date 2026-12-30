# Transport migration parity

Seven original dropdowns implemented: Fees Master, Pickup Point, Routes, Vehicles, Assign Vehicle, Route Pickup Point, Student Transport Fees.

- Monthly session fee master includes all 12 months in the configured start-month order, due dates, none/percentage/fixed fine, and first-month copy with month-end-safe date increments.
- Pickup point name and latitude/longitude with map link; route title; vehicle number/model/photo, manufacture year, registration/chassis, seating capacity, driver name/licence/contact and note.
- Multi-vehicle route assignment, pickup point list with monthly fare, distance, pickup time, reorder (up/down), reassignment, dependency checks.
- Student class/section search, route/vehicle/pickup details, monthly fee assignment/select all, paid/processing history protection. Existing campus assignment and fees tables are reused.
- Permission-gated, authenticated references through query parameters, session consistency, transactional guards, confirmation, shared toast, close editor after save, compact responsive shared Tailwind theme, no new normal CSS file.
- Live browser verified fee master cards, editable month form and vehicle registry/add form; corrected style collisions with Tailwind important utilities. All seven sidebar links present.
- Automated checks use temporary SQLite only; no existing school data modified. Legacy photos require separate storage import; separate Reports > Transport screen is not part of these seven dropdowns.
