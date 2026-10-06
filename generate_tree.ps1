# PROJECT TREE GENERATOR
# Carpetas que NO quieres incluir
$ExcludeFolders = @(
    ".git",
    "node_modules",
    "vendor",
    "storage",
    "bootstrap/cache",
    ".idea",
    ".vscode"
)

# Extensiones que NO quieres incluir
$ExcludeExtensions = @(
    ".log",
    ".lock",
    ".tmp"
)

function Show-Tree {
    param (
        [string]$Path,
        [string]$Prefix = ""
    )

    $items = Get-ChildItem -LiteralPath $Path -Force |
        Where-Object {
            # Excluir carpetas
            if ($_.PSIsContainer -and $ExcludeFolders -contains $_.Name) {
                return $false
            }

            # Excluir extensiones
            if (-not $_.PSIsContainer -and $ExcludeExtensions -contains $_.Extension) {
                return $false
            }

            # No incluir el propio PROJECT_TREE.md
            if ($_.Name -eq $OutputFile) {
                return $false
            }

            return $true
        } |
        Sort-Object @{Expression={$_.PSIsContainer}; Descending=$true}, Name

    for ($i = 0; $i -lt $items.Count; $i++) {

        $item = $items[$i]

        if ($i -eq $items.Count - 1) {
            $Branch = "└── "
            $NextPrefix = "$Prefix    "
        }
        else {
            $Branch = "├── "
            $NextPrefix = "$Prefix│   "
        }

        if ($item.PSIsContainer) {
            Add-Content $OutputFile "$Prefix$Branch$($item.Name)/"
            Show-Tree -Path $item.FullName -Prefix $NextPrefix
        }
        else {
            Add-Content $OutputFile "$Prefix$Branch$($item.Name)"
        }
    }
}

# Crear/reemplazar archivo
@"
# Project Tree

````text
$(Split-Path -Leaf (Get-Location))/
"@ | Set-Content $OutputFile

Show-Tree -Path (Get-Location).Path -Prefix ""

Add-Content $OutputFile '```'

Write-Host "PROJECT_TREE.md generado correctamente." -ForegroundColor Green