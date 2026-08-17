<?php

namespace App\Http\Controllers\Api;

use App\Concerns\AuthorizesOrganisation;
use App\Http\Resources\CommentResource;
use App\Jobs\AnalyzeCommentSentimentJob;
use App\Jobs\ExtractKpiFromCommentJob;
use App\Models\Activity;
use App\Models\Comment;
use App\Models\Project;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group 💬 Collaboration
 *
 * Fil de discussion (commentaires) au niveau projet ou activité. Poster un
 * commentaire alimente aussi la Boîte de réception (Inbox) : les personnes
 * @mentionnées reçoivent une notification "mentioned", et les autres
 * participants antérieurs du fil reçoivent "shared".
 */
class CommentController extends \App\Http\Controllers\Controller
{
    use AuthorizesOrganisation;

    public function __construct(protected NotificationService $notifications) {}

    public function forProject(Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $comments = $project->comments()->whereNull('activity_id')->with('author')->latest()->get();

        return response()->json(['data' => CommentResource::collection($comments)]);
    }

    public function storeForProject(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $validated = $request->validate(['content' => 'required|string|max:2000']);

        $comment = $project->comments()->create([
            'content' => $validated['content'],
            'author_id' => $request->user()->id,
        ])->load('author');

        $priorAuthorIds = $project->comments()
            ->whereNull('activity_id')
            ->where('id', '!=', $comment->id)
            ->distinct()
            ->pluck('author_id');

        $this->notifyThread($comment, $project, "/projects/{$project->id}#comments", $priorAuthorIds);
        AnalyzeCommentSentimentJob::dispatch($comment->id);
        // A2 — uniquement les commentaires de projet (pas d'activité), voir ExtractKpiFromCommentJob.
        ExtractKpiFromCommentJob::dispatch($comment->id);

        return response()->json(['message' => 'Commentaire ajouté', 'data' => new CommentResource($comment)], 201);
    }

    public function forActivity(Project $project, Activity $activity): JsonResponse
    {
        $this->authorizeProject($project);
        if ($activity->project_id !== $project->id) abort(404);

        $comments = $activity->comments()->with('author')->latest()->get();

        return response()->json(['data' => CommentResource::collection($comments)]);
    }

    public function storeForActivity(Request $request, Project $project, Activity $activity): JsonResponse
    {
        $this->authorizeProject($project);
        if ($activity->project_id !== $project->id) abort(404);

        $validated = $request->validate(['content' => 'required|string|max:2000']);

        $comment = $activity->comments()->create([
            'project_id' => $project->id,
            'content' => $validated['content'],
            'author_id' => $request->user()->id,
        ])->load('author');

        $priorAuthorIds = $activity->comments()
            ->where('id', '!=', $comment->id)
            ->distinct()
            ->pluck('author_id');
        if ($activity->responsible_id) {
            $priorAuthorIds->push($activity->responsible_id);
        }

        $this->notifyThread($comment, $project, "/projects/{$project->id}", $priorAuthorIds);
        AnalyzeCommentSentimentJob::dispatch($comment->id);

        return response()->json(['message' => 'Commentaire ajouté', 'data' => new CommentResource($comment)], 201);
    }

    /**
     * A1 — "Climat bénéficiaires" : répartition du sentiment des
     * commentaires des 30 derniers jours + extraits représentatifs des
     * retours négatifs/tendus (ceux qui méritent une attention). Les
     * commentaires pas encore analysés (job pas encore passé) sont
     * simplement absents du décompte, jamais comptés comme "neutral" par défaut.
     */
    public function sentimentSummary(Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $recent = $project->comments()
            ->whereNotNull('sentiment')
            ->where('created_at', '>=', now()->subDays(30))
            ->get();

        $counts = ['positive' => 0, 'neutral' => 0, 'negative' => 0, 'tense' => 0];
        foreach ($recent as $comment) {
            $counts[$comment->sentiment]++;
        }

        $needsAttention = $recent->whereIn('sentiment', ['negative', 'tense'])
            ->sortByDesc('created_at')
            ->take(5)
            ->load('author:id,name')
            ->map(fn (Comment $c) => [
                'id' => $c->id,
                'sentiment' => $c->sentiment,
                'excerpt' => \Illuminate\Support\Str::limit($c->content, 140),
                'author' => $c->author?->name,
                'created_at' => $c->created_at,
            ])->values();

        return response()->json(['data' => [
            'counts' => $counts,
            'total_analyzed' => $recent->count(),
            'needs_attention' => $needsAttention,
        ]]);
    }

    public function destroy(Request $request, Comment $comment): JsonResponse
    {
        $this->authorizeProject($comment->project ?? $comment->activity->project);

        $isOwner = $comment->author_id === $request->user()->id;
        $isPrivileged = in_array($request->user()->role, ['coordinator', 'super_admin'], true);

        if (!$isOwner && !$isPrivileged) {
            abort(403, 'Vous ne pouvez supprimer que vos propres commentaires.');
        }

        $comment->delete();

        return response()->json(['message' => 'Commentaire supprimé']);
    }

    /**
     * Notifie les personnes @mentionnées (type=mentioned) et les autres
     * participants antérieurs du fil (type=shared), à l'exclusion de l'auteur.
     */
    private function notifyThread(Comment $comment, Project $project, string $link, \Illuminate\Support\Collection $priorAuthorIds): void
    {
        $mentionedUserIds = collect();

        if (preg_match_all('/@(\w+)/u', $comment->content, $matches)) {
            $mentionedNames = collect($matches[1])->unique();
            $mentionedUsers = User::where('org_id', $project->org_id)
                ->where(function ($query) use ($mentionedNames) {
                    foreach ($mentionedNames as $name) {
                        $query->orWhere('name', 'like', "{$name}%");
                    }
                })
                ->get();

            foreach ($mentionedUsers as $user) {
                if ($user->id === $comment->author_id) {
                    continue;
                }
                $mentionedUserIds->push($user->id);
                $this->notifications->notifyUser(
                    $user,
                    'mentioned',
                    'Vous avez été mentionné(e)',
                    "{$comment->author->name} vous a mentionné(e) dans un commentaire sur \"{$project->name}\".",
                    $link,
                    ['comment_id' => $comment->id, 'project_id' => $project->id],
                );
            }
        }

        $sharedUserIds = $priorAuthorIds->unique()
            ->reject(fn ($id) => $id === $comment->author_id || $mentionedUserIds->contains($id));

        foreach (User::whereIn('id', $sharedUserIds)->get() as $user) {
            $this->notifications->notifyUser(
                $user,
                'shared',
                'Nouvelle mise à jour partagée',
                "{$comment->author->name} a partagé une mise à jour sur \"{$project->name}\".",
                $link,
                ['comment_id' => $comment->id, 'project_id' => $project->id],
            );
        }
    }
}
