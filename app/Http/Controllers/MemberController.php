<?php

namespace App\Http\Controllers;

use App\Models\Gallery;
use App\Models\Member;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;

class MemberController extends Controller
{
    public function index()
    {
        $members = Member::orderBy('member_type')
            ->orderBy('name')
            ->get();

        return Inertia::render('Admin/Members/Index', [
            'members' => $members,
        ]);
    }

    public function create()
    {
        return Inertia::render('Admin/Members/Create', [
            'galleries' => Gallery::latest('id')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'member_type' => 'required|string|max:255',
            'position' => 'nullable|string|max:255',
            'specialty' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'photo' => 'nullable|image|max:2048',
            'photo_path' => 'nullable|string|max:500',
        ]);

        $photoPath = null;
        if ($request->hasFile('photo')) {
            $photoPath = $request->file('photo')->store('members', 'public');
        } elseif (!empty($validated['photo_path']) && Gallery::where('image_path', $validated['photo_path'])->exists()) {
            $photoPath = $validated['photo_path'];
        }

        Member::create([
            'name' => $validated['name'],
            'member_type' => $validated['member_type'],
            'position' => $validated['position'] ?? null,
            'specialty' => $validated['specialty'] ?? null,
            'description' => $validated['description'] ?? null,
            'photo_path' => $photoPath,
        ]);

        return redirect()->route('admin.members.index')
            ->with('success', 'Anggota berhasil ditambahkan.');
    }

    public function edit(Member $member)
    {
        return Inertia::render('Admin/Members/Edit', [
            'member' => $member,
            'galleries' => Gallery::latest('id')->get(),
        ]);
    }

    public function update(Request $request, Member $member)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'member_type' => 'required|string|max:255',
            'position' => 'nullable|string|max:255',
            'specialty' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'is_active' => 'boolean',
            'photo' => 'nullable|image|max:2048',
            'photo_path' => 'nullable|string|max:500',
        ]);

        $oldOwnedPhoto = ($member->photo_path && str_starts_with($member->photo_path, 'members/'))
            ? $member->photo_path
            : null;

        if ($request->hasFile('photo')) {
            $member->photo_path = $request->file('photo')->store('members', 'public');
            if ($oldOwnedPhoto) {
                Storage::disk('public')->delete($oldOwnedPhoto);
            }
        } elseif (!empty($validated['photo_path'])
            && $validated['photo_path'] !== $member->photo_path
            && Gallery::where('image_path', $validated['photo_path'])->exists()) {
            $member->photo_path = $validated['photo_path'];
            if ($oldOwnedPhoto) {
                Storage::disk('public')->delete($oldOwnedPhoto);
            }
        }

        $member->update([
            'name' => $validated['name'],
            'member_type' => $validated['member_type'],
            'position' => $validated['position'] ?? null,
            'specialty' => $validated['specialty'] ?? null,
            'description' => $validated['description'] ?? null,
            'is_active' => $validated['is_active'] ?? $member->is_active,
        ]);

        return redirect()->route('admin.members.index')
            ->with('success', 'Anggota berhasil diperbarui.');
    }

    public function destroy(Member $member)
    {
        if ($member->photo_path && str_starts_with($member->photo_path, 'members/')) {
            Storage::disk('public')->delete($member->photo_path);
        }

        $member->delete();

        return redirect()->route('admin.members.index')
            ->with('success', 'Anggota berhasil dihapus.');
    }

    public function downloadTemplate()
    {
        $headers = ['Nama', 'Tipe Anggota', 'Posisi / Spesialisasi', 'Status Aktif (Ya/Tidak)'];
        $callback = function() use($headers) {
            $file = fopen('php://output', 'w');
            fputcsv($file, $headers);
            fputcsv($file, ['John Doe', 'Dewan Penasihat', 'Ketua', 'Ya']);
            fputcsv($file, ['Jane Doe', 'Pengurus', 'Sekretaris', 'Ya']);
            fclose($file);
        };

        return response()->stream($callback, 200, [
            "Content-type"        => "text/csv",
            "Content-Disposition" => "attachment; filename=template_anggota.csv",
            "Pragma"              => "no-cache",
            "Cache-Control"       => "must-revalidate, post-check=0, pre-check=0",
            "Expires"             => "0"
        ]);
    }

    private function isValidImportPath(string $path): bool
    {
        return !str_contains($path, '..')
            && preg_match('/^temp\/[A-Za-z0-9_-]+\.(csv|xlsx)$/', $path) === 1;
    }

    private function parseSpreadsheet(string $path): array
    {
        $fullPath = Storage::path($path);
        $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));

        $rows = [];
        if ($ext === 'csv') {
            $content = file_get_contents($fullPath);
            $lines = explode("\n", (string) $content);
            if (count($lines) > 0) {
                $firstLine = $lines[0];
                $delimiter = strpos($firstLine, ';') !== false ? ';' : ',';
                if (($handle = fopen($fullPath, 'r')) !== false) {
                    while (($data = fgetcsv($handle, 0, $delimiter)) !== false) {
                        $rows[] = $data;
                    }
                    fclose($handle);
                }
            }
            if (!empty($rows[0][0])) {
                $rows[0][0] = ltrim((string) $rows[0][0], "\xEF\xBB\xBF");
            }
        } elseif ($ext === 'xlsx') {
            if ($xlsx = \Shuchkin\SimpleXLSX::parse($fullPath)) {
                $rows = $xlsx->rows();
            } else {
                Log::error('SimpleXLSX Parse Error: ' . \Shuchkin\SimpleXLSX::parseError());
                throw new \Exception('Gagal membaca file Excel. Pastikan file tidak rusak.');
            }
        } else {
            throw new \Exception('Format file tidak didukung. Harap gunakan format .xlsx atau .csv');
        }

        return $rows;
    }

    public function previewImport(Request $request)
    {
        $request->validate([
            'file' => 'required|mimes:xlsx,csv,txt|max:5120',
        ]);

        $file = $request->file('file');
        $ext = strtolower((string) $file->getClientOriginalExtension());
        if (!in_array($ext, ['csv', 'xlsx'], true)) {
            return response()->json(['error' => 'Format file tidak didukung. Harap gunakan format .xlsx atau .csv'], 400);
        }

        $path = $file->storeAs('temp', Str::uuid()->toString() . '.' . $ext);

        try {
            $rows = $this->parseSpreadsheet($path);
        } catch (\Exception $e) {
            Storage::delete($path);
            return response()->json(['error' => $e->getMessage()], 400);
        }

        if (!empty($rows)) {
            $headers = [];
            $preview_data = [];
            foreach ($rows as $k => $r) {
                if ($k === 0) {
                    $headers = $r;
                } elseif ($k <= 5) {
                    $rowAssoc = [];
                    foreach ($headers as $idx => $header) {
                        $rowAssoc[$header] = $r[$idx] ?? null;
                    }
                    $preview_data[] = $rowAssoc;
                } else {
                    break;
                }
            }
            return response()->json([
                'filename' => $path,
                'headers' => $headers,
                'preview_data' => $preview_data,
            ]);
        }

        Storage::delete($path);
        return response()->json(['error' => 'File kosong atau tidak dapat dibaca. Pastikan file berisi data.'], 400);
    }

    public function processImport(Request $request)
    {
        $request->validate([
            'filename' => 'required|string|max:255',
            'mapping' => 'required|array',
            'mapping.name' => 'required|string|max:255',
            'mapping.member_type' => 'required|string|max:255',
        ]);

        $path = (string) $request->input('filename');
        $mapping = $request->input('mapping');

        if (!$this->isValidImportPath($path) || !Storage::exists($path)) {
            return response()->json(['error' => 'File tidak ditemukan atau tidak valid.'], 400);
        }

        try {
            $rows = $this->parseSpreadsheet($path);
        } catch (\Exception $e) {
            Storage::delete($path);
            return response()->json(['error' => $e->getMessage()], 400);
        }

        if (empty($rows)) {
            Storage::delete($path);
            return response()->json(['error' => 'Gagal membaca isi file.'], 400);
        }

        $header_values = [];
        $importedCount = 0;

        DB::transaction(function () use ($rows, $mapping, &$header_values, &$importedCount) {
            foreach ($rows as $k => $r) {
                if ($k === 0) {
                    $header_values = $r;
                    continue;
                }

                if (empty(array_filter($r, fn ($v) => $v !== null && $v !== ''))) {
                    continue;
                }

                $row = [];
                foreach ($header_values as $idx => $header) {
                    $row[$header] = $r[$idx] ?? null;
                }

                $name = trim((string) ($row[$mapping['name']] ?? ''));
                $tipe = trim((string) ($row[$mapping['member_type']] ?? ''));

                if ($name === '' || $tipe === '') {
                    continue;
                }

                $posisi = null;
                if (!empty($mapping['position']) && isset($row[$mapping['position']])) {
                    $trimmedPos = trim((string) $row[$mapping['position']]);
                    $posisi = $trimmedPos !== '' ? mb_substr($trimmedPos, 0, 255) : null;
                }

                $isActive = true;
                if (!empty($mapping['is_active']) && isset($row[$mapping['is_active']])) {
                    $aktifStr = strtolower(trim((string) $row[$mapping['is_active']]));
                    if ($aktifStr !== '') {
                        $isActive = in_array($aktifStr, ['ya', '1', 'aktif', 'true', 'yes'], true);
                    }
                }

                Member::create([
                    'name' => mb_substr($name, 0, 255),
                    'member_type' => mb_substr($tipe, 0, 255),
                    'position' => $posisi,
                    'is_active' => $isActive,
                ]);
                $importedCount++;
            }
        });

        Storage::delete($path);

        return response()->json([
            'success' => true,
            'message' => 'Berhasil mengimpor ' . $importedCount . ' data anggota.',
        ]);
    }
}
