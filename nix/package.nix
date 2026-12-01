{
  perSystem =
    {
      inputs',
      lib,
      pkgs,
      ...
    }:
    {
      packages.default = pkgs.php85.buildComposerProject2 {
        pname = "laravel-stoli";
        version = "0.0.0";
        composer = inputs'.maestro.packages.maestro;

        src = lib.fileset.toSource {
          root = ../.;
          fileset = lib.fileset.difference (lib.fileset.gitTracked ../.) (
            lib.fileset.unions [
              ../flake.nix
              ../flake.lock
              ../nix
            ]
          );
        };

        vendorHash = "sha256-iOdbZluZLHogSTznvrQ+SpJbgs7r6tRzTr/GEcJQ30c=";
      };
    };
}
