<?php
/**
 * BaseTrack - Base class for all track types
 * 
 * Provides common functionality that all track types need:
 * - writeMetadata() - Write track JSON config files
 * - Common utilities
 * 
 * All track types should extend this class to avoid code duplication.
 * 
 * @package MOOP\JBrowse\TrackTypes
 */

require_once __DIR__ . '/../GoogleSheetsParser.php';   // GoogleSheetsParser::sheetMetadata()

abstract class BaseTrack
{
    /**
     * @var PathResolver
     */
    protected $pathResolver;
    
    /**
     * @var ConfigManager
     */
    protected $config;
    
    /**
     * Constructor
     * 
     * @param PathResolver $pathResolver Path resolution handler
     * @param ConfigManager $config Configuration manager
     */
    public function __construct($pathResolver, $config)
    {
        $this->pathResolver = $pathResolver;
        $this->config = $config;
    }
    
    /**
     * The tabix index of a bgzipped track file (GFF, BED, VCF, PIF): a .tbi if there is one, else a
     * .csi. A .csi is what tabix makes for a genome with a sequence over 512 Mb (a .tbi cannot
     * address past that; the tammar wallaby's chr1 is 758 Mb). Until 2026-12-08 every sheet track
     * type wrote a .tbi into its config whatever was there, so a .csi-only track could not load.
     *
     * A local file: looked for on disk (.tbi, then $localExtra, then .csi). A file on another server
     * (the tracks server): asked over the network, .tbi first. When the server gives no clear
     * answer the .tbi is kept, as before, and the reason logged -- a server that is down during a
     * sync must not turn every track into an error.
     *
     * @param list<string> $localExtra other names a local .tbi may have (foo.tbi beside foo.bed.gz)
     * @return array{uri: string, type: string}  type 'TBI' or 'CSI', for the adapter's indexType
     * @throws Exception when there is no index at all
     */
    protected function tabixIndex(string $filePath, string $organism, string $assembly, array $localExtra = []): array
    {
        if (!preg_match('#^https?://#i', $filePath)) {
            foreach (array_merge([$filePath . '.tbi'], $localExtra, [$filePath . '.csi']) as $p) {
                if ($p !== $filePath && file_exists($p)) {
                    return ['uri' => $this->pathResolver->toWebUri($p), 'type' => substr($p, -4) === '.csi' ? 'CSI' : 'TBI'];
                }
            }
            throw new Exception("No index beside $filePath: make one with tabix (tabix --csi when a sequence is over 512 Mb)");
        }
        require_once __DIR__ . '/../track_token.php';
        require_once __DIR__ . '/../track_urls.php';
        foreach (['.tbi' => 'TBI', '.csi' => 'CSI'] as $ext => $type) {
            $there = moop_jbrowse_remote_file_status($filePath . $ext, $organism, $assembly);
            if ($there === true) return ['uri' => $filePath . $ext, 'type' => $type];
            if ($there === null) {
                error_log("Track index: could not ask whether $filePath$ext exists -- writing .tbi as before");
                return ['uri' => $filePath . '.tbi', 'type' => 'TBI'];
            }
        }
        throw new Exception("No index on the server for $filePath: neither .tbi nor .csi is there");
    }

    /**
     * Write track metadata to JSON file
     * 
     * Uses management_track_id for readable filename, but the JSON contains
     * the hash-based browser trackId for security.
     * 
     * Example:
     *   Filename: MOLNG-2707_S3-body-wall.bam.json  (readable)
     *   JSON trackId: track_cf878b97db  (secure hash)
     * 
     * @param string $organism Organism name
     * @param string $assembly Assembly ID
     * @param array $metadata Track metadata (with trackId and management_track_id)
     * @return string Path to written file
     * @throws Exception If write fails
     */
    public function writeMetadata(string $organism, string $assembly, array $metadata): string
    {
        // Use management_track_id for readable filename
        // Fall back to trackId if management_track_id not set (for backwards compatibility)
        $filenameId = $metadata['metadata']['management_track_id'] ?? $metadata['trackId'];
        
        $trackType = $this->getType();
        
        // Get metadata directory from ConfigManager
        $metadataBase = $this->config->getPath('metadata_path');
        $trackDir = "$metadataBase/jbrowse2-configs/tracks/$organism/$assembly/$trackType";
        
        // Create directory if needed
        if (!is_dir($trackDir)) {
            if (!mkdir($trackDir, 0755, true)) {
                throw new Exception("Failed to create metadata directory: $trackDir");
            }
        }
        
        // Write JSON file (use management ID for readable filename)
        $metadataFile = $trackDir . '/' . $filenameId . '.json';
        $json = json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        
        if (file_put_contents($metadataFile, $json) === false) {
            throw new Exception("Failed to write metadata file: $metadataFile");
        }
        
        return $metadataFile;
    }
    
    /**
     * Get track type identifier
     * Must be implemented by each track type
     * 
     * @return string Track type (e.g., 'bam', 'bigwig', 'vcf')
     */
    abstract public function getType(): string;

    /**
     * Absolute path to a command-line tool ('tabix', 'samtools'), or '' if it is not installed.
     * One lookup for every track type (they each had a private `which` copy). samtools'
     * configured path lives under blast_tools in site config, for historical reasons.
     */
    protected function tool(string $name): string
    {
        require_once __DIR__ . '/../../functions_system.php';
        return moop_tool($name, $name === 'samtools' ? 'blast_tools' : '');
    }
}
