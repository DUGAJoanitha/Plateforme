<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;

/**
 * Same shape as ProjectResource, minus custom_fields — verified unused by
 * the project-list page (Frontend/app/pages/projects/index.vue reads
 * description/funder_name/geographic_zone/reference_* straight off list
 * rows for its edit-modal prefill, but never reads custom_fields; that
 * field is only ever populated on the single-project detail view).
 */
class ProjectListResource extends ProjectResource
{
    public function toArray(Request $request): array
    {
        $data = parent::toArray($request);
        unset($data['custom_fields']);

        return $data;
    }
}
