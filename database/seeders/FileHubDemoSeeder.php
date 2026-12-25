<?php

namespace Database\Seeders;

use App\FileHub\FileHubAccess;
use App\FileHub\FileHubService;
use App\Models\FileHubFolder;
use App\Models\Setting;
use App\Models\User;
use App\Support\AdminModules;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Role;

/**
 * Sample folders and files for trying the File Hub and taking screenshots.
 * Local and testing only: `php artisan db:seed --class=FileHubDemoSeeder`.
 * All names, people and figures are made up.
 */
class FileHubDemoSeeder extends Seeder
{
    private string $tmp;

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new \RuntimeException('File Hub demo data is for local and testing environments only.');
        }

        foreach (['admin', 'super_admin', 'accounting', 'streamer', 'streamer_supervisor', 'streamer_assistant', 'fulfillment', 'fulfillment_admin'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $owner = $this->user(config('app.owner_email'), 'Sample Owner', 'admin');
        $this->user('maria.admin@example.test', 'Maria Lopez', 'admin');
        $this->user('jordan.fulfillment@example.test', 'Jordan Lee', 'fulfillment');
        $this->user('priya.fulfillment@example.test', 'Priya Shah', 'fulfillment_admin');
        $this->user('sam.streamer@example.test', 'Sam Carter', 'streamer');
        $this->user('taylor.supervisor@example.test', 'Taylor Brooks', 'streamer_supervisor');
        $this->user('casey.books@example.test', 'Casey Morgan', 'accounting');

        $enabled = AdminModules::enabledSlugs();
        if (! in_array('files', $enabled, true)) {
            Setting::set('enabled_admin_modules', json_encode([...$enabled, 'files'], JSON_THROW_ON_ERROR));
            AdminModules::flushMemo();
        }

        if (FileHubFolder::query()->exists()) return;

        $this->tmp = storage_path('app/file-hub-demo');
        @mkdir($this->tmp, 0775, true);
        $hub = app(FileHubService::class);
        $hub->createSuggestedFolders($owner);
        FileHubAccess::flush();

        $root = fn (string $name) => FileHubFolder::whereNull('parent_id')->where('name', $name)->value('id');
        $sub = function (string $parent, string $name, string $description = '') use ($hub, $owner, $root) {
            return $hub->createFolder($owner, $root($parent), $name, $description ?: null)->id;
        };

        $policies = $sub('Company', 'Policies', 'Signed-off company policies.');
        $handbook = $sub('Company', 'Handbook');
        $payroll = $sub('Accounting', 'Payroll 2026', 'Pay period summaries and payroll exports.');
        $tax = $sub('Accounting', 'Tax');
        $packing = $sub('Fulfillment', 'Packing guides');
        $onboarding = $sub('Training', 'Onboarding');
        $vendors = $sub('Inventory', 'Vendor documents');

        $put = function (int $folder, string $name, string $path, string $description = '', array $tags = []) use ($hub, $owner) {
            $hub->upload($owner, $folder, new UploadedFile($path, $name, null, null, true), $description ?: null, $tags);
        };

        $put($root('Company'), 'Employee Handbook 2026.pdf', $this->pdf('Employee Handbook 2026', [
            'Welcome' => 'This handbook covers how we work together: schedules, time off, conduct and the tools we use every day.',
            'Schedules' => 'Shifts are posted every Friday for the following week. Swap requests go to your supervisor at least 48 hours ahead.',
            'Time off' => 'Request time off in VortexOps under Time off. Requests are answered within three working days.',
            'Safety' => 'Keep walkways clear, lift with your legs, and report any injury the same day.',
        ]), 'The current handbook for every team.', ['handbook', 'policy']);
        $put($policies, 'Remote Work Policy.docx', $this->docx('Remote Work Policy', [
            ['h', 'Who this applies to'], ['p', 'Office and support staff whose work does not need the warehouse floor.'],
            ['h', 'Expectations'], ['li', 'Be reachable on Messages during your scheduled hours.'], ['li', 'Keep company documents in File Hub, not on personal drives.'], ['li', 'Lock your screen when you step away.'],
            ['h', 'Equipment'], ['p', 'Company laptops stay with the person they are issued to and are returned on the last day.'],
        ]), 'Approved March 2026.', ['policy']);
        $put($policies, 'Code of Conduct.pdf', $this->pdf('Code of Conduct', ['Respect' => 'Treat customers, viewers and each other with respect, on stream and off.', 'Honesty' => 'Describe products accurately. Never promise what a break cannot deliver.']), '', ['policy']);
        $put($handbook, 'Holiday Calendar 2026.xlsx', $this->xlsx(['Holidays' => [['Holiday', 'Date', 'Office', 'Warehouse'], ['New Year\'s Day', '2026-01-01', 'Closed', 'Closed'], ['Memorial Day', '2026-05-25', 'Closed', 'Open (half day)'], ['Independence Day', '2026-07-03', 'Closed', 'Closed'], ['Labor Day', '2026-09-07', 'Closed', 'Open (half day)'], ['Thanksgiving', '2026-11-26', 'Closed', 'Closed'], ['Christmas Day', '2026-12-25', 'Closed', 'Closed']]]));
        $put($handbook, 'Team photo.png', $this->png(960, 600, [124, 58, 237], 'Team day 2026'));

        $put($payroll, 'Payroll Summary - December.xlsx', $this->xlsx([
            'Summary' => [['Pay period', 'Employees', 'Hours', 'Gross pay', 'Taxes', 'Net pay'], ['Dec 1 - Dec 14', 18, 1342.5, 28455.10, 6120.44, 22334.66], ['Dec 15 - Dec 28', 19, 1410.0, 29880.25, 6427.12, 23453.13]],
            'By team' => [['Team', 'Hours', 'Gross pay'], ['Fulfillment', 1610, 30120.00], ['Streamers', 820, 19740.35], ['Office', 322.5, 8475.00]],
        ]), 'Totals only. Individual pay stubs stay in payroll.', ['payroll', 'december']);
        $put($payroll, 'Timesheet export.csv', $this->csv([['Employee', 'Team', 'Week', 'Hours'], ['Jordan Lee', 'Fulfillment', '2026-12-07', '38.5'], ['Priya Shah', 'Fulfillment', '2026-12-07', '41.0'], ['Sam Carter', 'Streamers', '2026-12-07', '22.0'], ['Taylor Brooks', 'Streamers', '2026-12-07', '30.0']]), '', ['payroll']);
        $put($tax, 'Sales tax filing checklist.txt', $this->txt("Sales tax filing checklist\n\n1. Export marketplace sales by state.\n2. Match totals to the monthly close.\n3. Save the filing confirmation in this folder.\n"));

        $put($root('Fulfillment'), 'Shipping Carrier Rates.xlsx', $this->xlsx(['Rates' => [['Carrier', 'Service', 'Up to 1 lb', 'Up to 3 lb', 'Up to 5 lb'], ['USPS', 'Ground Advantage', 4.75, 6.90, 8.40], ['USPS', 'Priority Mail', 8.20, 10.45, 13.10], ['UPS', 'Ground', 9.10, 11.25, 12.80]]]), '', ['shipping']);
        $put($packing, 'Packing Station Checklist.pdf', $this->pdf('Packing Station Checklist', ['Before you start' => 'Scan in at the station, check tape, sleeves, top loaders and labels.', 'Every order' => 'Match the slip to the bin, sleeve and top-load every card, photograph high-value items, then seal.', 'End of shift' => 'Clear the station, return unused supplies and log any damaged items.']), '', ['packing']);
        $put($packing, 'Slab packing photo.jpg', $this->png(800, 800, [234, 88, 12], 'Slab packing', 'jpg'));
        $put($packing, 'Box sizes.md', $this->txt("# Box sizes\n\n- Small: 6 x 4 x 2 in, up to 10 cards\n- Medium: 9 x 6 x 3 in, sealed boxes\n- Large: 12 x 10 x 6 in, cases\n"));

        $put($root('Streamers'), 'Show Prep Script.docx', $this->docx('Show Prep Script', [['h', 'Thirty minutes before'], ['li', 'Check the run sheet and break list.'], ['li', 'Test audio and both cameras.'], ['h', 'Opening'], ['p', 'Welcome everyone, explain the break format and remind viewers about shipping times.']]), '', ['streaming']);
        $put($root('Streamers'), 'Stream overlay.png', $this->png(1280, 720, [225, 29, 72], 'Overlay template'));

        $put($onboarding, 'Welcome Guide.pdf', $this->pdf('Welcome to the team', ['Your first day' => 'Meet your supervisor, set up VortexOps and walk the floor.', 'Your first week' => 'Shadow a station each day and finish the training checklist.']), '', ['onboarding']);
        $put($onboarding, 'Training checklist.xlsx', $this->xlsx(['Checklist' => [['Step', 'Owner', 'Done'], ['Set up VortexOps account', 'Admin', 'Yes'], ['Safety walkthrough', 'Supervisor', 'Yes'], ['Packing practice', 'Fulfillment lead', 'No']]]));

        $put($root('Inventory'), 'Receiving procedure.docx', $this->docx('Receiving procedure', [['h', 'When a shipment arrives'], ['li', 'Count boxes against the packing list.'], ['li', 'Photograph any damage before opening.'], ['li', 'Scan every item into VortexOps.']]));
        $put($vendors, 'Vendor contacts.csv', $this->csv([['Vendor', 'Category', 'Lead time (days)'], ['Northwind Supply', 'Packing materials', '5'], ['Summit Cards', 'Sealed product', '14'], ['Harbor Freight Lines', 'Freight', '3']]));
        $put($vendors, 'Supplier agreement.pdf', $this->pdf('Supplier agreement (sample)', ['Terms' => 'Sample terms for demonstration only.']));

        // A second version, so version history has something to show.
        $doc = \App\Models\FileHubDocument::where('name', 'Employee Handbook 2026.pdf')->first();
        if ($doc) {
            $hub->replaceVersion($owner, $doc, new UploadedFile($this->pdf('Employee Handbook 2026', ['Welcome' => 'Updated welcome section with the new break schedule.', 'Schedules' => 'Shifts are posted every Thursday for the following week.', 'Time off' => 'Request time off in VortexOps under Time off.']), 'Employee Handbook 2026.pdf', null, null, true), 'Updated shift posting day');
            $hub->toggleFavorite($owner, $doc);
            $hub->recordView($owner, $doc);
        }

        \Illuminate\Support\Facades\File::deleteDirectory($this->tmp);
    }

    private function user(string $email, string $name, string $role): User
    {
        $user = User::firstOrNew(['email' => $email]);
        $user->forceFill(['name' => $name, 'password' => Hash::make('file-hub-demo'), 'must_change_password' => false])->save();
        if (! $user->hasRole($role)) $user->assignRole($role);

        return $user->fresh();
    }

    private function path(string $ext): string
    {
        return $this->tmp.'/'.bin2hex(random_bytes(6)).'.'.$ext;
    }

    private function pdf(string $title, array $sections): string
    {
        $html = '<style>body{font-family:DejaVu Sans,sans-serif;color:#1f2937;margin:40px}h1{color:#5b21b6;font-size:26px;border-bottom:3px solid #7c3aed;padding-bottom:8px}h2{font-size:16px;margin-top:22px;color:#111827}p{font-size:12px;line-height:1.6}</style><h1>'.e($title).'</h1>';
        foreach ($sections as $h => $p) $html .= '<h2>'.e($h).'</h2><p>'.e($p).'</p><p>'.str_repeat(e($p).' ', 2).'</p>';
        $path = $this->path('pdf');
        Pdf::loadHTML($html)->setPaper('letter')->save($path);

        return $path;
    }

    private function xlsx(array $sheets): string
    {
        $book = new Spreadsheet();
        $book->removeSheetByIndex(0);
        foreach ($sheets as $name => $rows) {
            $sheet = $book->createSheet()->setTitle($name);
            $sheet->fromArray($rows);
            $sheet->getStyle('A1:'.$sheet->getHighestColumn().'1')->getFont()->setBold(true);
        }
        $path = $this->path('xlsx');
        (new Xlsx($book))->save($path);

        return $path;
    }

    private function docx(string $title, array $blocks): string
    {
        $p = fn (string $text, ?string $style = null, bool $list = false) => '<w:p><w:pPr>'.($style ? '<w:pStyle w:val="'.$style.'"/>' : '').($list ? '<w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr>' : '').'</w:pPr><w:r><w:t xml:space="preserve">'.htmlspecialchars($text, ENT_XML1).'</w:t></w:r></w:p>';
        $body = $p($title, 'Title');
        foreach ($blocks as [$type, $text]) $body .= match ($type) { 'h' => $p($text, 'Heading1'), 'li' => $p($text, null, true), default => $p($text) };
        $path = $this->path('docx');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.$body.'</w:body></w:document>');
        $zip->close();

        return $path;
    }

    private function csv(array $rows): string
    {
        $path = $this->path('csv');
        $h = fopen($path, 'w');
        foreach ($rows as $row) fputcsv($h, $row, ',', '"', '');
        fclose($h);

        return $path;
    }

    private function txt(string $text): string
    {
        $path = $this->path('txt');
        file_put_contents($path, $text);

        return $path;
    }

    private function png(int $w, int $h, array $rgb, string $label, string $ext = 'png'): string
    {
        $img = imagecreatetruecolor($w, $h);
        for ($y = 0; $y < $h; $y++) {
            $t = $y / $h;
            $c = imagecolorallocate($img, (int) ($rgb[0] * (1 - $t * .45)), (int) ($rgb[1] * (1 - $t * .45)), (int) min(255, $rgb[2] * (1 - $t * .2) + 30 * $t));
            imageline($img, 0, $y, $w, $y, $c);
        }
        $white = imagecolorallocatealpha($img, 255, 255, 255, 60);
        for ($i = 0; $i < 6; $i++) imagefilledellipse($img, (int) ($w * (.15 + $i * .15)), (int) ($h * (.3 + ($i % 2) * .35)), (int) ($w * .18), (int) ($w * .18), $white);
        imagestring($img, 5, 24, $h - 40, $label, imagecolorallocate($img, 255, 255, 255));
        $path = $this->path($ext);
        $ext === 'jpg' ? imagejpeg($img, $path, 88) : imagepng($img, $path);
        imagedestroy($img);

        return $path;
    }
}
