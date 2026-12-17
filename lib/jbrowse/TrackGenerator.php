<?php
/**
 * TrackGenerator - Main orchestrator for JBrowse track generation
 * 
 * This class coordinates all track generation activities:
 * - Loads track data from Google Sheets
 * - Validates track data
 * - Generates tracks by delegating to track type handlers
 * - Manages track type registry
 * - Handles errors and reporting
 * 
 * Used by both CLI and Web UI - all business logic is here.
 * 
 * Usage:
 *   $config = ConfigManager::getInstance();
 *   $generator = new TrackGenerator($config);
 *   
 *   // Load tracks from Google Sheet
 *   $tracks = $generator->loadFromSheet($sheetId, $gid, $organism, $assembly);
 *   
 *   // Generate all tracks
 *   $results = $generator->generateTracks($tracks, ['force' => [], 'dry_run' => false]);
 * 
 * @package MOOP\JBrowse
 */

require_once __DIR__ . '/PathResolver.php';
require_once __DIR__ . '/TrackTypes/TrackTypeInterface.php';
require_once __DIR__ . '/GoogleSheetsParser.php';

class TrackGenerator
{
    /**
     * @var ConfigManager
     */
    private $config;
    
    /**
     * @var PathResolver
     */
    private $pathResolver;
    
    /**
     * @var array Track type handlers registry
     */
    private $trackTypes = [];
    
    /**
     * @var GoogleSheetsParser
     */
    private $sheetsParser;
    
    /**
     * Constructor
     * 
     * Initializes components and registers track type handlers.
     * 
     * @param ConfigManager $config Configuration manager
     */
    public function __construct($config)
    {
        $this->config = $config;
        $this->pathResolver = new PathResolver($config);
        $this->sheetsParser = new GoogleSheetsParser();
        
        // Register track type handlers
        $this->registerTrackTypes();
    }
    
    /**
     * Register all track type handlers
     * 
     * Track type classes are loaded dynamically as needed.
     * To add a new track type:
     * 1. Create TrackTypes/{TypeName}Track.php implementing TrackTypeInterface
     * 2. Add entry to $trackTypeClasses array below
     * 3. Class will be auto-loaded when needed
     */
    private function registerTrackTypes()
    {
        // Map track type identifier to class name
        // NOTE: PAF, PIF, and MCScan are dual-assembly synteny tracks
        // and should be generated using generate_synteny_tracks_from_sheet.php
        $trackTypeClasses = [
            'bigwig' => 'BigWigTrack',
            'bam' => 'BamTrack',
            'combo' => 'ComboTrack',
            'auto' => 'AutoTrack',
            'vcf' => 'VCFTrack',
            'bed' => 'BEDTrack',
            'gtf' => 'GTFTrack',
            'gff' => 'GFFTrack',
            'cram' => 'CRAMTrack',
            'maf' => 'MAFTrack',  // Multiple alignment format (single-assembly)
            // Optional: 'bigbed' => 'BigBedTrack',  // For BigMaf conversion
            // Dual-assembly synteny tracks (NOT registered here):
            // - paf, pif, mcscan
            // Use: generate_synteny_tracks_from_sheet.php
        ];
        
        // Load and instantiate each track type
        foreach ($trackTypeClasses as $type => $className) {
            $classFile = __DIR__ . "/TrackTypes/$className.php";
            
            if (file_exists($classFile)) {
                require_once $classFile;
                
                if (class_exists($className)) {
                    $this->trackTypes[$type] = new $className($this->pathResolver, $this->config);
                } else {
                    error_log("TrackGenerator: Class $className not found in $classFile");
                }
            } else {
                error_log("TrackGenerator: Track type file not found: $classFile");
            }
        }
    }
    
    /**
     * Get track type handler
     * 
     * @param string $type Track type identifier
     * @return TrackTypeInterface|null Track handler or null if not found
     */
    public function getTrackTypeHandler($type)
    {
        return $this->trackTypes[$type] ?? null;
    }
    
    /**
     * Determine track type from file extension
     * 
     * @param string $path File path
     * @return string|null Track type or null if unknown
     */
    public function determineTrackType($path)
    {
        // Check for AUTO keyword - reference sequences and annotations
        // These are handled by assembly setup, not as separate tracks
        if (strtoupper(trim($path)) === 'AUTO') {
            return 'auto';
        }
        
        // Check against each registered track type
        foreach ($this->trackTypes as $type => $handler) {
            foreach ($handler->getValidExtensions() as $ext) {
                if (preg_match('/' . preg_quote($ext, '/') . '$/i', $path)) {
                    return $type;
                }
            }
        }
        
        return null;
    }
    
    /**
     * Load tracks from Google Sheet
     * 
     * Downloads sheet, parses content, and extracts track data.
     * 
     * @param string $sheetId Google Sheet ID
     * @param string $gid Sheet GID
     * @param string $organism Organism name
     * @param string $assembly Assembly ID
     * @return array ['regular' => [...], 'combo' => [...]]
     * @throws RuntimeException If sheet download or parsing fails
     */
    public function loadFromSheet($sheetId, $gid, $organism, $assembly)
    {
        // Download sheet content
        $content = $this->sheetsParser->download($sheetId, $gid);

        // A doubled column name: refuse, never read (the copies overwrite each other -> 0 tracks).
        $dup = GoogleSheetsParser::duplicateColumnsError($content);
        if ($dup !== '') throw new RuntimeException($dup);
        
        // Parse tracks
        $tracks = $this->sheetsParser->parseTracks($content, $organism, $assembly);
        
        // Validate columns
        $parsed = $this->sheetsParser->parseTSV($content);
        $validation = $this->sheetsParser->validateColumns($parsed);
        
        if (!$validation['valid']) {
            throw new RuntimeException(
                "Sheet missing required columns: " . implode(', ', $validation['missing'])
            );
        }
        
        return $tracks;
    }
    
    /**
     * Generate tracks
     * 
     * Processes array of tracks and generates each one.
     * 
     * @param array $tracks Tracks to generate ['regular' => [...], 'combo' => [...]]
     * @param array $options Options: force, dry_run, clean, regenerate
     * @return array Results with statistics
     */
    public function generateTracks($tracks, $options = [])
    {
        $results = [
            'success' => [],
            'failed' => [],
            'skipped' => [],
            'stats' => [
                'total' => 0,
                'created' => 0,
                'failed' => 0,
                'skipped' => 0
            ]
        ];
        
        // Get force list (empty array means force all)
        $forceIds = $options['force'] ?? null;
        $dryRun = !empty($options['dry_run']);
        
        // Rows that would share one browser track ID (same file, same FEATURE_FILTER): the browser
        // treats them as ONE track -- tick one, all tick, only one draws (found 2026-12-16).
        $byBrowserId = [];
        foreach ($tracks['regular'] as $track) {
            if (($track['browser_track_id'] ?? '') !== '') $byBrowserId[$track['browser_track_id']][] = $track['track_id'];
        }
        foreach ($byBrowserId as $ids) {
            if (count($ids) > 1) {
                $results['shared_ids'][] = $ids;
                echo "  ⚠ Same file, same filter -- the browser sees ONE track: " . implode(', ', $ids)
                   . " (give each row its own FEATURE_FILTER, or keep one row)\n";
            }
        }

        // Process regular tracks
        foreach ($tracks['regular'] as $track) {
            $results['stats']['total']++;
            
            // Determine if we should force regenerate this track
            $shouldForce = false;
            if ($forceIds !== null) {
                if (empty($forceIds)) {
                    // Empty array = force all
                    $shouldForce = true;
                } elseif (in_array($track['track_id'], $forceIds)) {
                    // Specific track ID in force list
                    $shouldForce = true;
                }
            }
            
            // Check if track exists
            $trackExists = $this->trackExists($track['track_id'], $track['organism'], $track['assembly']);
            
            // The browser track ID or the FEATURE_FILTER changed in the sheet: the JSON must be rebuilt
            // (a skipped track would keep its old ID and draw the whole file).
            if ($trackExists && !$shouldForce && $this->featureFilterChanged($track)) {
                $shouldForce = true;
                echo "  ♻ Filter or browser ID changed: " . $track['track_id'] . "\n";
            }

            if ($trackExists && !$shouldForce) {
                // Existing tracks are not regenerated -- but their ACCESS still follows the sheet.
                // Before 2026-10-20 a changed Access cell never reached a track that already had a
                // JSON file, so the sheet could say COLLABORATOR while the site served it PUBLIC.
                $trackFile = $this->findTrackFile($track['track_id'], $track['organism'], $track['assembly']);
                if ($this->syncExistingAccessLevel($trackFile, (string)($track['access_level'] ?? ''), $dryRun)) {
                    $results['access_updated'][] = $track['track_id'];
                    echo "  ⚿ Access updated: " . $track['track_id'] . " -> " . ($track['access_level'] ?: 'not set') . "\n";
                }
                // ...and so does what the sheet SAYS about it: name, category, description and the
                // descriptive columns. See syncExistingDescription().
                $changed = $this->syncExistingDescription($trackFile, $track, $dryRun);
                if ($changed) {
                    $results['description_updated'][] = $track['track_id'];
                    echo "  ✎ Updated: " . $track['track_id'] . " (" . implode(', ', $changed) . ")\n";
                }
                $results['skipped'][] = $track['track_id'];
                $results['stats']['skipped']++;
                continue;
            }
            
            // Output what we're doing
            if ($shouldForce && $trackExists) {
                echo "  ♻ Regenerating: " . $track['track_id'] . " (" . $track['name'] . ")\n";
            }
            
            // Generate track
            $result = $this->generateSingleTrack($track, ['force' => $shouldForce, 'dry_run' => $dryRun]);
            
            if ($result === 'skipped') {
                // Track generation was skipped (e.g., assembly already exists)
                $results['skipped'][] = $track['track_id'];
                $results['stats']['skipped']++;
                echo "  ⊘ Skipped: " . $track['track_id'] . " (already exists)\n";
            } elseif ($result === true) {
                $results['success'][] = [
                    'track_id' => $track['track_id'],
                    'name' => $track['name'],
                    'regenerated' => ($shouldForce && $trackExists)
                ];
                $results['stats']['created']++;
                
                // Show what was created/regenerated
                if ($shouldForce && $trackExists) {
                    echo "    ✓ Regenerated successfully\n";
                } else {
                    echo "  ✓ Created: " . $track['track_id'] . " (" . $track['name'] . ")\n";
                }
            } else {
                // Check why it failed
                $trackType = $this->determineTrackType($track['TRACK_PATH']);
                $errorMsg = 'Generation failed';
                
                if (!$trackType) {
                    $errorMsg = 'Unknown track type: ' . basename($track['TRACK_PATH']);
                } elseif (($track['feature_filter'] ?? '') !== '') {
                    require_once __DIR__ . '/feature_filter.php';
                    [, $filterError] = moop_jbrowse_feature_filter((string) $track['feature_filter']);
                    if ($filterError !== null) $errorMsg = 'FEATURE_FILTER: ' . $filterError;
                }
                
                $results['failed'][] = [
                    'track_id' => $track['track_id'],
                    'name' => $track['name'],
                    'error' => $errorMsg
                ];
                $results['stats']['failed']++;
                echo "  ✗ Failed: " . $track['track_id'] . " (" . $errorMsg . ")\n";
            }
        }
        
        // Process combo tracks
        if (!empty($tracks['combo'])) {
            echo "\nProcessing combo tracks...\n";
            echo str_repeat('-', 60) . "\n";
            
            foreach ($tracks['combo'] as $combo) {
                // Determine if we should force regenerate this track
                $shouldForce = false;
                if ($forceIds !== null) {
                    if (empty($forceIds)) {
                        // Empty array = force all
                        $shouldForce = true;
                    } elseif (in_array($combo['track_id'], $forceIds)) {
                        // Specific track ID in force list
                        $shouldForce = true;
                    }
                }
                
                // Check if track exists and should skip
                $trackFile = $this->config->getPath('site_path') . '/metadata/jbrowse2-configs/tracks/' . 
                            $combo['organism'] . '/' . $combo['assembly'] . '/combo/' . 
                            strtolower($combo['track_id']) . '.json';
                
                if (!$shouldForce && file_exists($trackFile)) {
                    // Access still follows the sheet (strictest member), as for regular tracks.
                    if ($this->syncExistingAccessLevel($trackFile, (string)($combo['access_level'] ?? ''), $dryRun)) {
                        $results['access_updated'][] = $combo['track_id'];
                        echo "  ⚿ Access updated: " . $combo['track_id'] . " -> " . ($combo['access_level'] ?: 'not set') . "\n";
                    }
                    // ...and so do its folder and shared description, worked out from its members
                    // (ComboTrack::describe()), through the same refresh as a single track.
                    if (isset($this->trackTypes['combo'])) {
                        $d = ComboTrack::describe($combo);
                        $changed = $this->syncExistingDescription($trackFile, [
                            'name'           => $combo['name'],
                            'category'       => implode(' / ', $d['category']),
                            'sheet_metadata' => $d['sheet'],
                        ], $dryRun);
                        if ($changed) {
                            $results['description_updated'][] = $combo['track_id'];
                            echo "  ✎ Updated: " . $combo['track_id'] . " (" . implode(', ', $changed) . ")\n";
                        }
                    }
                    echo "  ⊘ Skipping " . $combo['track_id'] . " (already exists, use --force to regenerate)\n";
                    $results['skipped'][] = $combo['track_id'];
                    $results['stats']['skipped']++;
                    continue;
                }
                
                $results['stats']['total']++;
                
                // Generate combo track
                if (isset($this->trackTypes['combo'])) {
                    $success = $this->trackTypes['combo']->generate(
                        $combo,
                        $combo['organism'],
                        $combo['assembly'],
                        ['dry_run' => $dryRun]
                    );
                    
                    if ($success) {
                        $results['success'][] = $combo['track_id'];
                        $results['stats']['created']++;
                    } else {
                        $results['failed'][] = [
                            'track_id' => $combo['track_id'],
                            'name' => $combo['name'],
                            'error' => 'Combo track generation failed'
                        ];
                        $results['stats']['failed']++;
                    }
                } else {
                    echo "    ✗ Combo track type not registered\n";
                    $results['failed'][] = [
                        'track_id' => $combo['track_id'],
                        'name' => $combo['name'],
                        'error' => 'Combo track type not available'
                    ];
                    $results['stats']['failed']++;
                }
            }
        }
        
        return $results;
    }
    
    /**
     * Generate a single track
     * 
     * @param array $trackData Track data
     * @param array $options Options: force, dry_run
     * @return bool|string True if successful, 'skipped' if skipped, false if failed
     */
    private function generateSingleTrack($trackData, $options = [])
    {
        // Determine track type
        $trackType = $this->determineTrackType($trackData['TRACK_PATH']);
        
        if (!$trackType) {
            // Don't output error here - let the calling function handle it
            return false;
        }
        
        // Get track handler
        $handler = $this->getTrackTypeHandler($trackType);
        
        if (!$handler) {
            // Don't output error here - let the calling function handle it
            return false;
        }
        
        // Validate track
        $validation = $handler->validate($trackData);
        if (!$validation['valid']) {
            // Don't output error here - let the calling function handle it
            return false;
        }
        
        // Generate track
        return $handler->generate(
            $trackData,
            $trackData['organism'],
            $trackData['assembly'],
            $options
        );
    }
    
    /**
     * Does the existing JSON differ from the sheet in browser track ID or filter? (FEATURE_FILTER,
     * lib/jbrowse/feature_filter.php). Only for feature tracks with a LinearBasicDisplay.
     */
    private function featureFilterChanged(array $track): bool
    {
        $file = $this->findTrackFile($track['track_id'], $track['organism'], $track['assembly']);
        $json = $file ? json_decode((string) @file_get_contents($file), true) : null;
        if (!is_array($json) || ($json['type'] ?? '') !== 'FeatureTrack') return false;
        if (($track['browser_track_id'] ?? '') !== '' && ($json['trackId'] ?? '') !== $track['browser_track_id']) return true;
        require_once __DIR__ . '/feature_filter.php';
        [$want] = moop_jbrowse_feature_filter((string) ($track['feature_filter'] ?? ''));
        $have = $json['displays'][0]['jexlFilters'] ?? [];
        return $want !== $have;
    }

    /**
     * Check if track exists
     * 
     * @param string $trackId Track ID
     * @param string $organism Organism name
     * @param string $assembly Assembly ID
     * @return bool True if track exists
     */
    /**
     * The JSON file of an existing track (same search as trackExists()), or null.
     */
    public function findTrackFile($trackId, $organism, $assembly): ?string
    {
        $baseDir = $this->config->getPath('metadata_path') . "/jbrowse2-configs/tracks/$organism/$assembly";
        foreach (['bigwig', 'bam', 'vcf', 'gff', 'gtf', 'bed', 'cram', 'paf', 'maf', 'combo', 'auto'] as $typeDir) {
            $trackFile = "$baseDir/$typeDir/$trackId.json";
            if (file_exists($trackFile)) return $trackFile;
        }
        return null;
    }

    /**
     * Set an existing track's metadata.access_level to the sheet's value when they differ
     * (compared case-insensitively; '' = not set). Only that field changes. Gene tracks
     * (metadata.gene_set) are never touched -- they follow their gene set.
     *
     * @return bool true when the file was (or, on a dry run, would be) updated
     */
    public function syncExistingAccessLevel(?string $trackFile, string $level, bool $dryRun = false): bool
    {
        if ($trackFile === null || !is_file($trackFile)) return false;
        $def = json_decode((string)file_get_contents($trackFile), true);
        if (!is_array($def) || (string)($def['metadata']['gene_set'] ?? '') !== '') return false;
        $current = trim((string)($def['metadata']['access_level'] ?? ''));
        $level   = trim($level);
        if (array_key_exists('access_level', $def['metadata'] ?? []) && strcasecmp($current, $level) === 0) return false;
        if ($dryRun) return true;
        $def['metadata']['access_level'] = $level;
        if (file_put_contents($trackFile, json_encode($def, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) {
            error_log("TrackGenerator: could not update access_level in $trackFile");
            return false;
        }
        return true;
    }

    /**
     * Bring an existing track's DESCRIPTION up to date with its sheet row, without regenerating it.
     *
     * A sync skips tracks that already have a JSON file (regenerating means re-reading remote
     * files, and BAM tracks recount their reads), so until 2026-10-23 an edited NAME, CATEGORY,
     * DESCRIPTION or descriptive column never reached a track that existed -- the sheet said one
     * thing, the browser showed another, and only "force" fixed it. Same trap as the access level
     * above, closed the same way: these fields are copied from the row on every sync.
     *
     * Only what the sheet describes is touched: name, category, metadata.description and
     * metadata.google_sheets_metadata (GoogleSheetsParser::sheetMetadata()). The file location,
     * displays, colours and anything computed when the track was generated are left alone. Gene
     * set tracks are not sheet tracks and are skipped, as for access.
     *
     * @param string|null $trackFile Existing track JSON
     * @param array       $track     Track data from GoogleSheetsParser::parseTracks()
     * @param bool        $dryRun    Report what would change without writing
     * @return string[] The fields that changed (empty when nothing did)
     */
    public function syncExistingDescription(?string $trackFile, array $track, bool $dryRun = false): array
    {
        if ($trackFile === null || !is_file($trackFile)) return [];
        $def = json_decode((string)file_get_contents($trackFile), true);
        if (!is_array($def) || (string)($def['metadata']['gene_set'] ?? '') !== '') return [];

        $changed = [];
        $name = trim((string)($track['name'] ?? ''));
        if ($name !== '' && ($def['name'] ?? null) !== $name) {
            $def['name'] = $name; $changed[] = 'name';
        }
        $category = trim((string)($track['category'] ?? ''));
        if ($category !== '' && ($def['category'] ?? null) !== GoogleSheetsParser::categoryPath($category)) {
            $def['category'] = GoogleSheetsParser::categoryPath($category); $changed[] = 'category';
        }
        $description = trim((string)($track['description'] ?? ''));
        if (($def['metadata']['description'] ?? '') !== $description) {
            $def['metadata']['description'] = $description; $changed[] = 'description';
        }
        // The key's presence is what marks a sheet track for clean (isSheetOriginTrack()), so a
        // track that has it keeps it even when its row's descriptive cells are now all empty.
        $sheet = GoogleSheetsParser::sheetMetadata($track);
        $had = array_key_exists('google_sheets_metadata', $def['metadata'] ?? []);
        if (($sheet || $had) && ($def['metadata']['google_sheets_metadata'] ?? null) !== $sheet) {
            $def['metadata']['google_sheets_metadata'] = $sheet; $changed[] = 'metadata';
        }

        if (!$changed || $dryRun) return $changed;
        if (file_put_contents($trackFile, json_encode($def, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) {
            error_log("TrackGenerator: could not update the description in $trackFile");
            return [];
        }
        return $changed;
    }

    public function trackExists($trackId, $organism, $assembly)
    {
        // Check all track type directories
        $metadataDir = $this->config->getPath('metadata_path');
        $baseDir = "$metadataDir/jbrowse2-configs/tracks/$organism/$assembly";
        
        if (!is_dir($baseDir)) {
            return false;
        }
        
        // Check each track type directory
        $trackTypeDirs = ['bigwig', 'bam', 'vcf', 'gff', 'gtf', 'bed', 'cram', 'paf', 'maf', 'combo', 'auto'];
        
        foreach ($trackTypeDirs as $typeDir) {
            $trackFile = "$baseDir/$typeDir/$trackId.json";
            if (file_exists($trackFile)) {
                return true;
            }
        }
        
        return false;
    }
    
    /**
     * Get track status for organism/assembly
     * 
     * Returns list of existing tracks.
     * 
     * @param string $organism Organism name
     * @param string $assembly Assembly ID
     * @return array List of track IDs and metadata
     */
    public function getTrackStatus($organism, $assembly)
    {
        $tracks = [];
        
        $metadataDir = $this->config->getPath('metadata_path');
        $baseDir = "$metadataDir/jbrowse2-configs/tracks/$organism/$assembly";
        
        if (!is_dir($baseDir)) {
            return $tracks;
        }
        
        // Scan each track type directory
        $trackTypeDirs = ['bigwig', 'bam', 'vcf', 'bed', 'gtf', 'gff', 'cram', 'paf', 'maf', 'combo'];
        
        foreach ($trackTypeDirs as $typeDir) {
            $fullPath = "$baseDir/$typeDir";
            if (!is_dir($fullPath)) {
                continue;
            }
            
            $files = glob("$fullPath/*.json");
            foreach ($files as $file) {
                $trackId = basename($file, '.json');
                $metadata = loadJsonFile($file, []);
                
                $tracks[] = [
                    'track_id' => $trackId,
                    'type' => $typeDir,
                    'name' => $metadata['name'] ?? $trackId,
                    'category' => $metadata['category'] ?? 'Unknown',
                    'file' => $file,
                    'sheet_origin' => self::isSheetOriginTrack($typeDir, $metadata)
                ];
            }
        }
        
        return $tracks;
    }
    
    /**
     * Did this track JSON come from a Google Sheet?
     *
     * Only sheet-origin tracks may be removed by a sheet sync. The gene annotation track
     * ({gene_set}_genes.json) is written by gene-set registration into the same gff/
     * directory and is never a sheet row, so "not in the sheet" says nothing about it.
     *
     * The test is a POSITIVE marker rather than a list of things to protect, so a track
     * of unknown origin is kept: every sheet track type records google_sheets_metadata,
     * and combo/ is written only by ComboTrack. A sheet row with no metadata columns at
     * all carries no marker and is therefore never cleaned — delete it from the track
     * listing instead. Leaving a stale track is recoverable; deleting a gene track is
     * what took the Congeria gene models out of the browser on 2026-10-01.
     *
     * @param string $typeDir Track type directory the JSON lives in
     * @param array $trackJson Decoded track JSON
     * @return bool True if a sheet sync wrote this track
     */
    public static function isSheetOriginTrack($typeDir, $trackJson)
    {
        if ($typeDir === 'combo') {
            return true;
        }
        $metadata = $trackJson['metadata'] ?? [];
        return is_array($metadata) && array_key_exists('google_sheets_metadata', $metadata);
    }
    
    /**
     * Pick the tracks a clean should remove: sheet-origin tracks whose id is no longer
     * in the sheet. Combo files are named by the lowercased track id, so ids are
     * compared case-insensitively.
     *
     * @param array $existingTracks Tracks as returned by getTrackStatus()
     * @param array $sheetTrackIds Track IDs from sheet (regular AND combo)
     * @return array The subset of $existingTracks to remove
     */
    public static function selectOrphanedTracks($existingTracks, $sheetTrackIds)
    {
        $inSheet = array_flip(array_map('strtolower', $sheetTrackIds));
        $orphans = [];
        foreach ($existingTracks as $track) {
            if (empty($track['sheet_origin'])) {
                continue;
            }
            if (!isset($inSheet[strtolower($track['track_id'])])) {
                $orphans[] = $track;
            }
        }
        return $orphans;
    }
    
    /**
     * Clean orphaned tracks
     * 
     * Removes sheet-origin tracks that are no longer in the sheet. Tracks that did not
     * come from a sheet (the gene annotation track) are never touched.
     * 
     * @param array $sheetTrackIds Track IDs from sheet (regular AND combo)
     * @param string $organism Organism name
     * @param string $assembly Assembly ID
     * @param bool $dryRun Report what would be removed without removing it
     * @return array Track IDs removed (or that would be, on a dry run)
     */
    public function cleanOrphanedTracks($sheetTrackIds, $organism, $assembly, $dryRun = false)
    {
        $orphans = self::selectOrphanedTracks($this->getTrackStatus($organism, $assembly), $sheetTrackIds);
        $removed = [];
        
        foreach ($orphans as $track) {
            if ($dryRun || unlink($track['file'])) {
                $removed[] = $track['track_id'];
            }
        }
        
        return $removed;
    }
    
}
