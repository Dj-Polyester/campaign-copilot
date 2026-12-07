#!/usr/bin/env bash
set -eu
cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.."
failed=0

# Check a published branch points to this revision without printing remote credentials.
published=false
for remote in $(git remote); do
    case "$(git remote get-url "$remote")" in
        *github.com[:/]*|*gitlab.com[:/]*)
            if git ls-remote --heads "$remote" | awk -v rev="$(git rev-parse HEAD)" '$1==rev {found=1} END {exit !found}'; then
                published=true
            fi ;;
    esac
done
if [[ "$published" != true ]]; then
    echo 'Missing a GitHub/GitLab branch at the current revision.' >&2
    ((failed+=1))
fi

# Presence is automatic; provenance and completeness of an export require human review.
if [[ ! -d ai-sessions ]] || [[ -z "$(find ai-sessions -type f -size +0c ! -name '.*' ! -iname 'readme*' -print -quit)" ]]; then
    echo 'Missing a nonempty Claude session export under ai-sessions/.' >&2
    ((failed+=1))
fi
printf "Teslim: %d/2\n" "$((2-failed))"
((failed == 0))
