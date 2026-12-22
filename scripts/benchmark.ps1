$ErrorActionPreference='Stop'
$env:XDEBUG_MODE='off'
foreach($n in 50000,60000,70000){
  $runs=foreach($i in 1..22){
    $sample=php artisan lab:import $n --fresh | ConvertFrom-Json
    if($LASTEXITCODE -or $sample.saved -ne $n -or $sample.count -ne $n){throw "Invalid run $i"}
    if($i -gt 2){$sample}
  }
  $runs | ConvertTo-Json | Set-Content "storage/$n.json" -Encoding utf8
}