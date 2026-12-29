<?php

// Runs in the classic kernel; the restore follows its module content/restore
$id = (int)getenv( 'IMAGE_TEST_ID' );
$action = getenv( 'IMAGE_TEST_ACTION' );
// As every script of the kernel: this loads the active extensions, among them the names of the tables of line 5
$script = eZScript::instance( array( 'use-session' => false, 'use-modules' => true, 'use-extensions' => true ) );
$script->startup();
$script->initialize();
$user = eZUser::fetch( 14 );
if ( !$user instanceof eZUser )
{
    throw new RuntimeException( 'No user 14 in ' . get_class( eZDB::instance() ) . ', extensions: ' . implode( ' ', eZExtension::activeExtensions() ) );
}
eZUser::setCurrentlyLoggedInUser( $user, 14 );
$object = eZContentObject::fetch( $id );
if ( !$object instanceof eZContentObject )
{
    throw new RuntimeException( "No object $id" );
}
switch ( $action )
{
    case 'remove-version':
        eZContentObjectVersion::fetchVersion( 1, $id )->removeThis();
        break;
    case 'remove':
    case 'trash':
        eZContentObjectTreeNode::removeSubtrees( array( $object->attribute( 'main_node_id' ) ), $action === 'trash' );
        break;
    case 'restore':
        $version = $object->attribute( 'current' );
        foreach ( $version->attribute( 'node_assignments' ) as $assignment )
        {
            $assignment->purge();
        }
        $version->assignToNode( 2, true );
        $object->setAttribute( 'status', eZContentObject::STATUS_DRAFT );
        $object->store();
        $version->setAttribute( 'status', eZContentObjectVersion::STATUS_DRAFT );
        $version->store();
        $object->restoreObjectAttributes();
        eZOperationHandler::execute( 'content', 'publish', array( 'object_id' => $id, 'version' => $version->attribute( 'version' ) ) );
        eZContentObjectTrashNode::purgeForObject( $id );
        eZContentCacheManager::clearContentCacheIfNeeded( $id );
        break;
}
echo "classic kernel: $action $id done\n";
