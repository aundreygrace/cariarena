<?php

namespace App\Http\Controllers\Venue;

use App\Http\Controllers\Controller;
use App\Models\Jadwal;
use App\Models\Pemesanan;
use App\Models\Venue;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class JadwalController extends Controller
{
    public function index()
    {
        $user = Auth::user();
    
        $venue = Venue::where('user_id', $user->id)->first();
        if (!$venue) {
            return redirect()->back()->with('error', 'Anda belum memiliki venue');
        }
    
        $jadwals = Jadwal::with(['pemesanan.user', 'venue'])
            ->byVenue($venue->id)
            ->orderBy('tanggal', 'desc')
            ->orderBy('waktu_mulai', 'asc')
            ->get();
    
        $bookingsData = [];
    
        foreach ($jadwals as $jadwal) {
    
            // ✅ WAJIB: formattedDate (FIX ERROR)
            $formattedDate = $jadwal->tanggal
                ? $jadwal->tanggal->format('Y-m-d')
                : now()->format('Y-m-d');
    
            // ✅ Format waktu
            $timeStart = $jadwal->waktu_mulai
                ? date('H:i', strtotime($jadwal->waktu_mulai))
                : '00:00';
    
            $timeEnd = $jadwal->waktu_selesai
                ? date('H:i', strtotime($jadwal->waktu_selesai))
                : '00:00';
    
            $timeRange = $timeStart . ' - ' . $timeEnd;
    
            // ===============================
            // JIKA ADA PEMESANAN
            // ===============================
            if ($jadwal->pemesanan) {
    
                $isUserBooking = (bool) $jadwal->pemesanan->user;
    
                $bookingsData[$formattedDate][] = [
                    'time' => $timeRange,
                    'available' => false,
                    'name' => $isUserBooking
                        ? $jadwal->pemesanan->user->name
                        : $jadwal->pemesanan->nama_customer,
    
                    'price' => 'Rp ' . number_format(
                        $jadwal->pemesanan->total_biaya ?? 0,
                        0,
                        ',',
                        '.'
                    ),
    
                    'detail' => [
                        'nama' => $isUserBooking
                            ? $jadwal->pemesanan->user->name
                            : $jadwal->pemesanan->nama_customer,
    
                        'sumber' => $isUserBooking ? 'User' : 'Offline',
                        'tempat' => $venue->name,
                        'tanggal' => $jadwal->tanggal
                            ? date('d F Y', strtotime($jadwal->tanggal))
                            : '-',
                        'durasi' => ($jadwal->pemesanan->durasi ?? 0) . ' jam',
                        'biaya' => number_format(
                            $jadwal->pemesanan->total_biaya ?? 0,
                            0,
                            ',',
                            '.'
                        ),
                        'status' => $jadwal->pemesanan->status ?? '-',
                    ],
                ];
    
            }
            // ===============================
            // JIKA AVAILABLE (BELUM DIBOOK)
            // ===============================
            else {
                $bookingsData[$formattedDate][] = [
                    'time' => $timeRange,
                    'available' => true,
                    'name' => '',
                    'price' => 'Rp ' . number_format(
                        $venue->price_per_hour ?? 0,
                        0,
                        ',',
                        '.'
                    ) . '/jam',
                    'detail' => null,
                ];
            }
        }
    
        // ===============================
        // STATISTIK
        // ===============================
        try {
            $totalBookings = Pemesanan::byVenue($venue->id)->count();
    
            $confirmedBookings = Pemesanan::byVenue($venue->id)
                ->denganStatus(['Terkonfirmasi', 'Selesai'])
                ->count();
    
            $pendingBookings = Pemesanan::byVenue($venue->id)
                ->denganStatus('Menunggu')
                ->count();
    
            $todayRevenue = Pemesanan::byVenue($venue->id)
                ->hariIni()
                ->denganStatus(['Terkonfirmasi', 'Selesai'])
                ->sum('total_biaya') ?? 0;
    
            $totalRevenue = Pemesanan::byVenue($venue->id)
                ->denganStatus(['Terkonfirmasi', 'Selesai'])
                ->sum('total_biaya') ?? 0;
    
        } catch (\Exception $e) {
            $totalBookings = 0;
            $confirmedBookings = 0;
            $pendingBookings = 0;
            $todayRevenue = 0;
            $totalRevenue = 0;
        }
    
        return view('venue.jadwal.index', compact(
            'bookingsData',
            'totalBookings',
            'confirmedBookings',
            'pendingBookings',
            'todayRevenue',
            'totalRevenue'
        ));
    }    
       

    public function aturJadwal()
    {
        $user = Auth::user();
        $venue = Venue::where('user_id', $user->id)->first();
        
        if (!$venue) {
            return redirect()->back()->with('error', 'Anda belum memiliki venue');
        }
        
        return view('venue.jadwal.atur-jadwal', compact('venue'));
    }

    public function store(Request $request)
    {
        $user = Auth::user();
        $venue = Venue::where('user_id', $user->id)->first();
    
        if (!$venue) {
            return redirect()->back()->with('error', 'Anda belum memiliki venue');
        }
    
        $request->validate([
            'tanggal'        => 'required|date|after_or_equal:today',
            'waktu_mulai'    => 'required|date_format:H:i',
            'waktu_selesai'  => 'required|date_format:H:i|after:waktu_mulai',
            'status'         => 'required|in:Available,Booked',
            'catatan'        => 'nullable|string|max:500',
            'nama_customer'  => 'nullable|string|max:100',
        ]);
    
        $isConflict = Jadwal::where('venue_id', $venue->id)
            ->where('tanggal', $request->tanggal)
            ->where(function ($q) use ($request) {
                $q->whereBetween('waktu_mulai', [$request->waktu_mulai, $request->waktu_selesai])
                  ->orWhereBetween('waktu_selesai', [$request->waktu_mulai, $request->waktu_selesai])
                  ->orWhere(function ($qq) use ($request) {
                      $qq->where('waktu_mulai', '<=', $request->waktu_mulai)
                         ->where('waktu_selesai', '>=', $request->waktu_selesai);
                  });
            })
            ->exists();
    
        if ($isConflict) {
            return redirect()->back()->with('error', 'Jadwal bertabrakan');
        }
    
        DB::transaction(function () use ($request, $venue) {
    
            $jadwal = Jadwal::create([
                'venue_id'     => $venue->id,
                'tanggal'      => $request->tanggal,
                'waktu_mulai'  => $request->waktu_mulai,
                'waktu_selesai'=> $request->waktu_selesai,
                'catatan'      => $request->catatan ?? 'Booking offline',
                'status'       => $request->status,
            ]);
    
            if ($request->status === 'Booked') {
                $mulai = \Carbon\Carbon::createFromTimeString($jadwal->waktu_mulai);
                $selesai = \Carbon\Carbon::createFromTimeString($jadwal->waktu_selesai);
                $durasi = $mulai->diffInMinutes($selesai) / 60;
    
                Pemesanan::create([
                    'jadwal_id'     => $jadwal->id,
                    'venue_id'      => $venue->id,
                    'user_id'       => null,
                    'nama_customer' => $request->nama_customer ?? 'Pelanggan Offline',
                    'status'        => 'Terkonfirmasi',
                    'source'        => 'offline',
                    'durasi'        => $durasi,
                    'total_biaya'   => $durasi * $venue->price_per_hour,
                ]);
            }
        });
    
        return redirect()->route('venue.jadwal.index')->with('success', 'Jadwal berhasil ditambahkan');
    }
    

    public function edit($id)
    {
        $user = Auth::user();
        $venue = Venue::where('user_id', $user->id)->first();
        
        if (!$venue) {
            return redirect()->back()->with('error', 'Anda belum memiliki venue');
        }
        
        $jadwal = Jadwal::where('id', $id)->where('venue_id', $venue->id)->firstOrFail();
        
        return view('venue.jadwal.edit', compact('jadwal'));
    }

    public function update(Request $request, $id)
    {
        $user = Auth::user();
        $venue = Venue::where('user_id', $user->id)->first();
        
        if (!$venue) {
            return redirect()->back()->with('error', 'Anda belum memiliki venue');
        }
        
        $jadwal = Jadwal::where('id', $id)->where('venue_id', $venue->id)->firstOrFail();
        
        $request->validate([
            'tanggal' => 'required|date',
            'waktu_mulai' => 'required',
            'waktu_selesai' => 'required',
            'catatan' => 'nullable|string'
        ]);
        
        try {
            $jadwal->update([
                'tanggal' => $request->tanggal,
                'waktu_mulai' => $request->waktu_mulai,
                'waktu_selesai' => $request->waktu_selesai,
                'catatan' => $request->catatan
            ]);
            
            return redirect()->route('venue.jadwal.index')->with('success', 'Jadwal berhasil diperbarui');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Gagal memperbarui jadwal: ' . $e->getMessage());
        }
    }

    public function destroy($id)
    {
        $user = Auth::user();
        $venue = Venue::where('user_id', $user->id)->first();
        
        if (!$venue) {
            return redirect()->back()->with('error', 'Anda belum memiliki venue');
        }
        
        $jadwal = Jadwal::where('id', $id)->where('venue_id', $venue->id)->firstOrFail();
        
        try {
            // Cek apakah jadwal sudah memiliki pemesanan
            if ($jadwal->pemesanan) {
                return redirect()->back()->with('error', 'Tidak dapat menghapus jadwal yang sudah memiliki pemesanan');
            }
            
            $jadwal->delete();
            
            return redirect()->route('venue.jadwal.index')->with('success', 'Jadwal berhasil dihapus');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Gagal menghapus jadwal: ' . $e->getMessage());
        }
    }

    // PERBAIKAN: Method API dengan error handling
    public function getMonthlyStatus(Request $request)
    {
        try {
            $user = Auth::user();
            $venue = Venue::where('user_id', $user->id)->first();
            
            if (!$venue) {
                return response()->json(['error' => 'Venue tidak ditemukan'], 404);
            }
            
            $year = $request->get('year', date('Y'));
            $month = $request->get('month', date('m'));
            
            $startDate = "{$year}-{$month}-01";
            $endDate = date('Y-m-t', strtotime($startDate));
            
            $bookings = Pemesanan::byVenue($venue->id)
                ->rentangTanggal($startDate, $endDate)
                ->denganStatus(['Terkonfirmasi', 'Selesai'])
                ->get()
                ->groupBy(function($item) {
                    return date('Y-m-d', strtotime($item->tanggal_booking));
                })
                ->map(function($item) {
                    return $item->count();
                });
            
            return response()->json($bookings);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Terjadi kesalahan: ' . $e->getMessage()], 500);
        }
    }

    public function getDailySchedule(Request $request)
    {
        try {
            $user = Auth::user();
            $venue = Venue::where('user_id', $user->id)->first();
            
            if (!$venue) {
                return response()->json(['error' => 'Venue tidak ditemukan'], 404);
            }
            
            $date = $request->get('date', date('Y-m-d'));
            
            $schedules = Jadwal::where('venue_id', $venue->id)
                ->where('tanggal', $date)
                ->with('pemesanan')
                ->orderBy('waktu_mulai', 'asc')
                ->get()
                ->map(function($jadwal) {
                    $timeStart = $jadwal->waktu_mulai ? date('H:i', strtotime($jadwal->waktu_mulai)) : '00:00';
                    $timeEnd = $jadwal->waktu_selesai ? date('H:i', strtotime($jadwal->waktu_selesai)) : '00:00';
                    
                    return [
                        'id' => $jadwal->id,
                        'time' => $timeStart . ' - ' . $timeEnd,
                        'available' => !$jadwal->pemesanan,
                        'name' => $jadwal->pemesanan ? $jadwal->pemesanan->nama_customer : '',
                        'price' => $jadwal->pemesanan ? 
                            'Rp ' . number_format($jadwal->pemesanan->total_biaya ?? 0, 0, ',', '.') : 
                            'Rp ' . number_format($jadwal->venue->price_per_hour ?? 0, 0, ',', '.') . '/jam',
                        'detail' => $jadwal->pemesanan ? [
                            'nama' => $jadwal->pemesanan->nama_customer ?? 'Tidak ada nama',
                            'tempat' => $jadwal->venue->name ?? 'Venue tidak ditemukan',
                            'tanggal' => $jadwal->tanggal ? date('d F Y', strtotime($jadwal->tanggal)) : 'Tanggal tidak tersedia',
                            'durasi' => ($jadwal->pemesanan->durasi ?? 0) . ' jam',
                            'biaya' => number_format($jadwal->pemesanan->total_biaya ?? 0, 0, ',', '.'),
                            'status' => $jadwal->pemesanan->status ?? 'Tidak diketahui'
                        ] : null
                    ];
                });
            
            return response()->json($schedules);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Terjadi kesalahan: ' . $e->getMessage()], 500);
        }
    }
}