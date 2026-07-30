<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\DocumentCollaborator;
use App\Models\User;
use App\Events\DocumentContentUpdated;
use App\Events\UserJoinedDocument;
use App\Events\UserLeftDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DocumentController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function index()
    {
        $documents = Document::where('owner_id', Auth::id())
            ->orWhereHas('collaborators', function ($query) {
                $query->where('user_id', Auth::id());
            })
            ->latest()
            ->paginate(20);

        return view('documents.index', compact('documents'));
    }

    public function create()
    {
        return view('documents.create');
    }

    public function store(Request $request)
    {
        $request->validate([
            'title' => 'required|string|max:255',
        ]);

        $document = Document::create([
            'title' => $request->title,
            'content' => '<p>Start writing here...</p>',
            'owner_id' => Auth::id(),
            'slug' => Str::random(12),
        ]);

        $document->createVersion(Auth::id(), 'Initial version');

        return redirect()->route('documents.show', $document->slug)
            ->with('success', 'Document created successfully!');
    }

    public function show($slug)
    {
        $document = Document::where('slug', $slug)->firstOrFail();

        if (!$document->hasAccess(Auth::user())) {
            abort(403, 'You do not have access to this document.');
        }

        $collaborators = $document->collaborators()->get();
        $versions = $document->versions()->with('user')->latest()->limit(50)->get();

        return view('documents.show', compact('document', 'collaborators', 'versions'));
    }

    public function update(Request $request, Document $document)
    {
        if (!$document->hasAccess(Auth::user(), 'edit')) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $request->validate([
            'content' => 'nullable|string',
            'title' => 'nullable|string|max:255',
        ]);

        if ($request->has('title')) {
            $document->title = $request->title;
        }

        if ($request->has('content')) {
            $oldContent = $document->content;
            $document->content = $request->content;
            
            // Auto-save version every 10 changes (simplified)
            $versionCount = $document->versions()->count();
            if ($versionCount % 10 === 0 && $versionCount > 0) {
                $document->createVersion(Auth::id(), 'Auto-saved version');
            }
        }

        $document->save();

        if ($request->has('content')) {
            broadcast(new DocumentContentUpdated($document, Auth::user(), $document->content))->toOthers();
        }

        return response()->json([
            'success' => true,
            'document' => $document
        ]);
    }

    public function addCollaborator(Request $request, Document $document)
    {
        if (!$document->hasAccess(Auth::user(), 'admin')) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $request->validate([
            'email' => 'required|email|exists:users,email',
            'permission' => 'required|in:view,edit,admin',
        ]);

        $user = User::where('email', $request->email)->first();

        if ($document->owner_id === $user->id) {
            return response()->json(['error' => 'Cannot add document owner as collaborator'], 400);
        }

        DocumentCollaborator::updateOrCreate(
            ['document_id' => $document->id, 'user_id' => $user->id],
            ['permission' => $request->permission]
        );

        return response()->json(['success' => true, 'user' => $user]);
    }

    public function removeCollaborator(Document $document, $userId)
    {
        if (!$document->hasAccess(Auth::user(), 'admin')) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        DocumentCollaborator::where('document_id', $document->id)
            ->where('user_id', $userId)
            ->delete();

        return response()->json(['success' => true]);
    }

    public function join($slug)
    {
        $document = Document::where('slug', $slug)->firstOrFail();
        
        if (!$document->hasAccess(Auth::user())) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        broadcast(new UserJoinedDocument($document, Auth::user()))->toOthers();

        return response()->json(['success' => true]);
    }

    public function leave($slug)
    {
        $document = Document::where('slug', $slug)->firstOrFail();
        
        broadcast(new UserLeftDocument($document, Auth::user()))->toOthers();

        return response()->json(['success' => true]);
    }

    // ========== METHOD BARU UNTUK MENGHAPUS FILE ==========

    /**
     * Soft delete - Pindahkan dokumen ke trash
     */
    public function softDelete($id)
    {
        $document = Document::findOrFail($id);
        
        // Cek apakah user adalah owner atau admin collaborator
        if (!$document->hasAccess(Auth::user(), 'admin')) {
            abort(403, 'You do not have permission to delete this document.');
        }

        $document->delete(); // Soft delete jika menggunakan SoftDeletes trait
        // Atau jika tidak pakai SoftDeletes, gunakan:
        // $document->deleted_at = now();
        // $document->save();

        return redirect()->route('documents.index')
            ->with('success', 'Document moved to trash.');
    }

    /**
     * Hapus permanen - Menghapus dokumen dari database
     */
    public function permanentDelete($id)
    {
        $document = Document::withTrashed()->findOrFail($id);
        
        // Hanya owner yang bisa menghapus permanen
        if ($document->owner_id !== Auth::id()) {
            abort(403, 'Only document owner can permanently delete this document.');
        }

        DB::beginTransaction();
        try {
            // Hapus relasi collaborator terlebih dahulu
            DocumentCollaborator::where('document_id', $document->id)->delete();
            
            // Hapus semua versi dokumen
            $document->versions()->delete();
            
            // Hapus event log jika ada
            // $document->events()->delete();
            
            // Hapus dokumen secara permanen
            $document->forceDelete();
            
            DB::commit();
            
            return redirect()->route('documents.index')
                ->with('success', 'Document permanently deleted.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Failed to delete document: ' . $e->getMessage());
        }
    }

    /**
     * Restore dokumen dari trash
     */
    public function restore($id)
    {
        $document = Document::withTrashed()->findOrFail($id);
        
        if (!$document->hasAccess(Auth::user(), 'admin')) {
            abort(403, 'You do not have permission to restore this document.');
        }

        $document->restore();

        return redirect()->route('documents.index')
            ->with('success', 'Document restored successfully.');
    }

    /**
     * Lihat semua dokumen di trash (soft deleted)
     */
    public function trash()
    {
        $documents = Document::onlyTrashed()
            ->where('owner_id', Auth::id())
            ->latest('deleted_at')
            ->paginate(20);

        return view('documents.trash', compact('documents'));
    }

    /**
     * Hapus semua dokumen yang sudah lama (misal > 30 hari)
     */
    public function cleanOldDocuments()
    {
        $days = 30; // Atur sesuai kebutuhan
        
        DB::beginTransaction();
        try {
            $documents = Document::onlyTrashed()
                ->where('deleted_at', '<', now()->subDays($days))
                ->get();
            
            $count = 0;
            foreach ($documents as $document) {
                // Hapus relasi
                DocumentCollaborator::where('document_id', $document->id)->delete();
                $document->versions()->delete();
                $document->forceDelete();
                $count++;
            }
            
            DB::commit();
            
            return response()->json([
                'success' => true,
                'message' => "{$count} old documents cleaned up."
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Hapus beberapa dokumen sekaligus (batch delete)
     */
    public function batchDelete(Request $request)
    {
        $request->validate([
            'document_ids' => 'required|array',
            'document_ids.*' => 'exists:documents,id',
            'permanent' => 'boolean'
        ]);

        $documents = Document::whereIn('id', $request->document_ids)
            ->where('owner_id', Auth::id())
            ->get();

        $deletedCount = 0;

        foreach ($documents as $document) {
            if ($request->permanent) {
                // Hapus permanen
                DocumentCollaborator::where('document_id', $document->id)->delete();
                $document->versions()->delete();
                $document->forceDelete();
            } else {
                // Soft delete
                $document->delete();
            }
            $deletedCount++;
        }

        $message = $request->permanent 
            ? "{$deletedCount} documents permanently deleted."
            : "{$deletedCount} documents moved to trash.";

        return redirect()->route('documents.index')
            ->with('success', $message);
    }
}