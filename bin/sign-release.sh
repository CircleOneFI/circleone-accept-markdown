#!/usr/bin/env bash
# Usage: bin/sign-release.sh vX.Y.Z
#
# Signs the draft release that .github/workflows/release.yml made for a tag, and publishes it. Sites install an update
# only when its zip carries a signature of a key in AcceptMarkdown\RELEASE_KEYS for that release, so this runs on the
# maintainer's computer with the key git signs commits with. It builds the zip here from the tag exactly as the
# workflow does, checks that the draft's zip holds the same files, signs the zip built here (never bytes from GitHub)
# and replaces the draft's zip with it.
set -euo pipefail
cd "$(dirname "$0")/.."

tag="${1:?usage: bin/sign-release.sh vX.Y.Z}"
repo="CircleOneFI/circleone-accept-markdown"
slug="circleone-accept-markdown"
namespace="circleone-accept-markdown-release"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

[[ $tag =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "the tag must be vMAJOR.MINOR.PATCH" >&2; exit 1; }

if [ "$(gh release view "$tag" --repo "$repo" --json isDraft --jq .isDraft)" != "true" ]; then
    echo "$tag is not a draft release. Only a draft is signed: release a new version." >&2
    exit 1
fi

commit="$(git rev-parse "$tag^{commit}")"
remote="$(git ls-remote origin "refs/tags/$tag^{}" "refs/tags/$tag" | tail -1 | cut -f1)"
if [ "$commit" != "$remote" ] || ! git merge-base --is-ancestor "$commit" main; then
    echo "$tag here ($commit) is not the pushed $tag ($remote) on main." >&2
    exit 1
fi

# The same files and the same zip command as the "Build the plugin zip" step of release.yml, from the tag.
mkdir -p "$work/build/$slug"
git archive --format=tar "$tag" "$slug.php" readme.txt LICENSE languages vendor_prefixed | tar -x -C "$work/build/$slug"
(cd "$work/build" && zip -rq -X "$work/local.zip" "$slug")

gh release download "$tag" --repo "$repo" --pattern "$slug.zip" --dir "$work/release"
mkdir "$work/released" "$work/local"
unzip -q "$work/release/$slug.zip" -d "$work/released"
unzip -q "$work/local.zip" -d "$work/local"
if ! diff -r "$work/released" "$work/local" >/dev/null; then
    echo "The zip of the draft release differs from $tag built here. Not signed:" >&2
    diff -rq "$work/released" "$work/local" >&2 || true
    exit 1
fi

key="$(git config --get user.signingkey)"
case "$key" in
    ssh-*) printf '%s\n' "$key" > "$work/key.pub" ;;
    *) cp "${key/#\~/$HOME}" "$work/key.pub" ;;
esac
signer="$(git config --get gpg.ssh.program || echo ssh-keygen)"
# No extension: ssh-keygen appends .sig, some signers replace the extension.
cp "$work/local.zip" "$work/payload"
"$signer" -Y sign -n "$namespace-$tag" -f "$work/key.pub" "$work/payload"
mkdir "$work/upload"
cp "$work/local.zip" "$work/upload/$slug.zip"
mv "$work/payload.sig" "$work/upload/$slug.zip.sig"

# Check the signature as the plugin does: with the tag's own code and the keys it trusts, from the files just zipped.
# The plugin file registers its hooks when it loads, so add_action() and add_filter() are stubbed.
# shellcheck disable=SC2016 # PHP code, the variables are PHP's
if ! php -r 'define( "ABSPATH", "/" ); function add_action() {} function add_filter() {} require $argv[1]; exit( AcceptMarkdown\verifySignature( $argv[2], (string) file_get_contents( $argv[3] ), AcceptMarkdown\RELEASE_KEYS, $argv[4] ) ? 0 : 1 );' "$work/build/$slug/$slug.php" "$work/upload/$slug.zip" "$work/upload/$slug.zip.sig" "$tag"; then
    echo "The plugin would refuse this signature: is your key in AcceptMarkdown\\RELEASE_KEYS?" >&2
    exit 1
fi

gh release upload "$tag" "$work/upload/$slug.zip" "$work/upload/$slug.zip.sig" --repo "$repo" --clobber
gh release edit "$tag" --repo "$repo" --draft=false --latest
echo "Published $tag with its signature."
