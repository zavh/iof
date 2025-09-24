#!/bin/bash

input_file="filelist.txt"
base_dir="/home/billing/iofreport/backend/processed"
source ./lftp.sh
# Read input file line by line
while IFS= read -r line; do
    # Split filename into 3 parts
    IFS="." read -r p1 p2 p3 <<< "$line"
    if [[ -z "$p3" ]]; then
        continue
    fi

    # Split 3rd part by "Missing"
    part1="${p3%%Missing*}"
    part2="${p3##*Missing}"

    if [[ -z "$part1" || -z "$part2" ]]; then
        continue
    fi

    # Extract first 8 characters from part1 and build cdrdate YYYY_MM_DD
    rawdate="${part1:0:8}"
    cdrdate="${rawdate:0:4}_${rawdate:4:2}_${rawdate:6:2}"

    # Remove leading zeros from sequence
    sequence=$(echo "$part2" | sed 's/^0*//')
    [[ -z "$sequence" ]] && sequence="0"

    # Build target directory
    target_dir="$base_dir/$cdrdate"

    if [[ -d "$target_dir" ]]; then
        # Loop through .done files
        for donefile in "$target_dir"/*.done; do
            [[ -e "$donefile" ]] || continue  # skip if none

            filename=$(basename "$donefile")
            IFS="." read -r d1 d2 d3 d4 d5 <<< "$filename"

            if [[ -n "$d4" ]]; then
                # Remove leading zeros from done sequence
                doneSequence=$(echo "$d4" | sed 's/^0*//')
                [[ -z "$doneSequence" ]] && doneSequence="0"

                # Compare
                if [[ "$doneSequence" == "$sequence" ]]; then
                    echo "$filename"
		    upload_file "$base_dir/$cdrdate/$filename"
                fi
            fi
        done
    fi
done < "$input_file"

