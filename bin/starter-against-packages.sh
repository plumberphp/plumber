#!/usr/bin/env bash
# Copies examples/starter to <new-dir>, set up to install this checkout's packages/ instead of Packagist's: what
# `composer create-project plumberphp/starter` gives once they are released, with the same ^1.x constraints.
# CI runs its tests and builds its image from the copy. Usage: bin/starter-against-packages.sh <new-dir>
set -euo pipefail

root=$(cd "$(dirname "$0")/.." && pwd)
dest=${1:?usage: bin/starter-against-packages.sh <new-dir>}
[ ! -e "$dest" ] || { echo "$dest already exists" >&2; exit 1; }
mkdir -p "$dest"

# The project as it ships (no vendor/, caches or .env), with the packages inside it, where a Docker build sees them.
(cd "$root/examples/starter" && git ls-files -z --cached --others --exclude-standard | tar --null -T - -cf -) |
    tar -xf - -C "$dest"
(cd "$root" && git ls-files -z --cached --others --exclude-standard packages | tar --null -T - -cf -) |
    tar -xf - -C "$dest"
mv "$dest/packages" "$dest/.packages"

# A path repository that gives every package the branch alias (1.0.x-dev), so ^1.0 resolves to it; and the image's
# dependency layer copies the packages first.
php -r '
    [, $dir, $alias] = $argv;
    $versions = [];
    foreach (glob("{$dir}/.packages/*/composer.json") as $package) {
        $versions[json_decode(file_get_contents($package), true, flags: JSON_THROW_ON_ERROR)["name"]] = $alias;
    }
    $project = json_decode(file_get_contents("{$dir}/composer.json"), true, flags: JSON_THROW_ON_ERROR);
    $project["repositories"] = [
        ["type" => "path", "url" => ".packages/*", "options" => ["symlink" => false, "versions" => $versions]],
    ];
    $project["minimum-stability"] = "dev";
    file_put_contents("{$dir}/composer.json", json_encode($project, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

    $layer = "COPY composer.json composer.lock* ./\n";
    $dockerfile = file_get_contents("{$dir}/Dockerfile");
    substr_count($dockerfile, $layer) === 1 || throw new RuntimeException("Dockerfile: no single \"{$layer}\" line.");
    file_put_contents("{$dir}/Dockerfile", str_replace($layer, "COPY .packages ./.packages\n{$layer}", $dockerfile));
' "$dest" "$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["extra"]["branch-alias"]["dev-main"];' \
    "$root/packages/core/composer.json")"

echo "examples/starter, against this checkout's packages, is in $dest"
