<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreArticleRequest;
use App\Models\Article;
use App\Models\Gallery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class ArticleController extends Controller
{
    public function index(): RedirectResponse
    {
        return redirect()->route('content.index');
    }

    public function manageIndex(): Response
    {
        $articles = Article::query()
            ->with('author:id,name')
            ->latest('id')
            ->get();

        return Inertia::render('Admin/Articles/Index', [
            'articles' => $articles,
        ]);
    }

    public function create(): RedirectResponse
    {
        return redirect()->route('content.create', ['type' => 'article']);
    }

    public function adminCreate(): RedirectResponse
    {
        return redirect()->route('content.create', ['type' => 'article']);
    }

    public function edit(Article $article): Response
    {
        return Inertia::render('Admin/Articles/Edit', [
            'article' => $article,
            'galleries' => \App\Models\Gallery::latest('id')->get(),
        ]);
    }

    public function update(Request $request, Article $article): RedirectResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'content' => ['required', 'string'],
            'is_featured' => ['required', 'boolean'],
            'image' => ['nullable', 'image', 'max:5120'],
            'image_path' => ['nullable', 'string', 'max:500'],
        ]);

        $oldOwnedImage = ($article->image_path && str_starts_with($article->image_path, 'articles/'))
            ? $article->image_path
            : null;

        if ($request->hasFile('image')) {
            $article->image_path = $request->file('image')->store('articles', 'public');
            if ($oldOwnedImage) {
                Storage::disk('public')->delete($oldOwnedImage);
            }
        } elseif (!empty($validated['image_path'])
            && $validated['image_path'] !== $article->image_path
            && Gallery::where('image_path', $validated['image_path'])->exists()) {
            $article->image_path = $validated['image_path'];
            if ($oldOwnedImage) {
                Storage::disk('public')->delete($oldOwnedImage);
            }
        }

        $article->update([
            'title' => $validated['title'],
            'content' => $validated['content'],
            'is_featured' => $validated['is_featured'],
        ]);

        return redirect()->route('admin.articles.index')->with('success', 'Artikel berhasil diperbarui.');
    }

    public function destroy(Article $article): RedirectResponse
    {
        if ($article->image_path && str_starts_with($article->image_path, 'articles/')) {
            Storage::disk('public')->delete($article->image_path);
        }

        $article->delete();

        return redirect()->route('admin.articles.index')->with('success', 'Artikel berhasil dihapus.');
    }

    public function store(StoreArticleRequest $request): RedirectResponse
    {
        $user = Auth::user();

        if ($user === null || !$user->hasAnyRole(['admin', 'pelatih', 'coach'])) {
            return redirect()->route('dashboard')->with('error', 'Anda tidak memiliki izin upload artikel.');
        }

        $imagePath = $request->file('image')?->store('articles', 'public');

        Article::query()->create([
            'user_id' => $user->id,
            'title' => $request->string('title')->toString(),
            'content' => $request->string('content')->toString(),
            'image_path' => $imagePath,
            'is_featured' => $request->boolean('is_featured') && $user->hasRole('admin'),
        ]);

        return redirect()->route('articles.upload')->with('success', 'Artikel berhasil diupload.');
    }
}
